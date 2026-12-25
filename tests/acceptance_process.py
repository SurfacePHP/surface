"""Run one isolated test command, preserving live output even after a timeout."""
import hashlib
import os
from pathlib import Path
import shutil
import signal
import subprocess as sp
import tempfile


def terminate(group, sig):
    try:
        os.killpg(group, sig)
    except ProcessLookupError:
        pass


def stop_on_term():
    # A parent runner may time out while we are supervising another process
    # group. Unwind normally so that group gets its own shutdown signal.
    def interrupt(signum, frame):
        signal.signal(signum, signal.SIG_IGN)
        raise KeyboardInterrupt("Test driver terminated")
    signal.signal(signal.SIGTERM, interrupt)


def capture(command, root, env, timeout, *, log=None):
    """Fill in command metadata and return text (a diagnostic tail for logged jobs)."""
    if log:
        command["log"] = str(log.relative_to(root))
        log.parent.mkdir(parents=True, exist_ok=True)
    command["timeoutSeconds"] = timeout
    # A file also avoids a blocked read on a pipe inherited by a grandchild.
    with (log.open("x+b") if log else tempfile.TemporaryFile()) as stream:
        with sp.Popen(command["argv"], env=env, cwd=command.get("cwd"), stdout=stream, stderr=sp.STDOUT,
                      stdin=sp.DEVNULL, start_new_session=True) as child:
            try:
                child.wait(timeout=timeout)
            except (sp.TimeoutExpired, KeyboardInterrupt):
                command["interrupted"] = True
                terminate(child.pid, signal.SIGTERM)
                try:
                    child.wait(timeout=5)
                except sp.TimeoutExpired:
                    pass
                finally:
                    # The group leader may have exited first, leaving a worker
                    # that ignored SIGTERM. Only address this new session.
                    terminate(child.pid, signal.SIGKILL)
                    child.wait()
                if not log:
                    with tempfile.NamedTemporaryFile(dir=root, prefix="interrupted-", suffix=".log",
                                                     delete=False) as dest:
                        stream.seek(0)
                        shutil.copyfileobj(stream, dest)
                        command["log"] = Path(dest.name).name
                raise
            finally:
                stream.seek(0)
                command.update(exit=child.returncode, stdoutSha256=hashlib.file_digest(stream, "sha256").hexdigest())
        length = stream.seek(0, os.SEEK_END)
        stream.seek(max(0, length - 8192) if log else 0)
        return stream.read().decode("utf-8", "replace")
