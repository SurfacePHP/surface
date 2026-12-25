#!/usr/bin/python3
"""Test Linux Web and Hybrid server-side PHP plugins using a local installed SDK."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import platform
import shutil
import signal
import subprocess as sp
import sys
import tempfile
import time

HERE = Path(__file__).resolve().parent
ROUTES = ["device.info", "text_to_speech.speak", "text_to_speech.isSpeaking",
          "text_to_speech.poll", "files.open", "files.poll"]


def require(ok, reason):
    if not ok:
        raise RuntimeError(reason)


def picker():
    home = Path.home()
    require(HERE == home / "bin" and (home / "fixture").is_file(), "Not a test picker")
    require("--file-selection" in sys.argv and "--timeout=300" in sys.argv, "Invalid picker flags")
    signal.alarm(8)
    (home / "picker-pid").write_text(str(os.getpid()))
    signal.pause()


def sha(path):
    with path.open("rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()


def running(pid, tool):
    try:
        return bytes(tool) in Path(f"/proc/{pid}/cmdline").read_bytes().split(b"\0")
    except (FileNotFoundError, ProcessLookupError):
        return False


def scenario(home, bundle, env, action):
    for file in ("response", "tts-pids", "picker-pid"):
        (home / file).unlink(missing_ok=True)
    env = dict(env, PATH=str(home / "bin"), SURFACE_OPERATION_PROBE=action, SURFACE_WEB_SOCKET="ignored")
    stop = time.monotonic() + 7
    proc = sp.Popen([bundle / "surface", "--check"], cwd=home, env=env, stdin=sp.DEVNULL,
                    stdout=sp.PIPE, stderr=sp.PIPE)
    try:
        if action == "crash":
            while not (home / "response").exists() and proc.poll() is None and time.monotonic() < stop:
                time.sleep(0.02)
            require((home / "response").exists(), "Missing pending request during interruption")
            proc.kill()
        stdout, stderr = proc.communicate(timeout=10)
    finally:
        if proc.poll() is None:
            proc.kill()
            proc.wait(timeout=5)
    if action == "crash":
        require(proc.returncode == -signal.SIGKILL, "Web host not interrupted")
    else:
        # Never persist the PHP access log: launch paths may contain the handshake token.
        require(proc.returncode == 0 and b"Surface web check passed (HTTP 200)" in stdout and
                b"Fatal error" not in stderr and b"Warning:" not in stderr, f"Web check failed ({proc.returncode})")
    response = json.loads((home / "response").read_bytes())
    checks = response["checks"]
    if action == "disabled":
        require(checks == ["disabled"] and not response["socket"], "Unexpected default bridge")
    else:
        require(len(checks) == (6 if action == "no-poll" else 7), "Missing operation checks")
        path = Path(response["socket"])
        require(path.parent.parent == home and path.name == "native", "Unexpected socket path")
        if action != "crash":
            require(not path.parent.exists(), "Socket directory retained at shutdown")
            checks.append("socket removed")
    tracked = [(response["pid"], bundle / "php.bin")]
    if action not in ("disabled", "no-poll"):
        for name, helper in [("tts-pids", "espeak-ng"), ("picker-pid", "zenity")]:
            data = (home / name).read_text().splitlines()
            require(len(data) == 1, "Unexpected helper invocations")
            tracked.append((int(data[0].split()[0]), home / "bin" / helper))
    stop = time.monotonic() + 1
    while any(running(*pair) for pair in tracked) and time.monotonic() < stop:
        time.sleep(0.02)
    for pid, tool in tracked:
        if running(pid, tool):
            os.kill(pid, signal.SIGKILL)
            raise RuntimeError(f"Orphaned {tool.name}")
        checks.append(f"{tool.name} exited")
    return checks


def run(args, home):
    app = home / "Web Ω"
    env = dict(HOME=str(home), LANG="C.UTF-8", PATH=os.environ["PATH"], TMPDIR=str(home),
               XDG_DATA_HOME=str(home / "data"), XDG_CACHE_HOME=str(home / "cache"),
               COMPOSER_DISABLE_NETWORK="1", COMPOSER_HOME=str(home / "composer"))
    if release := os.getenv("SURFACE_LOCAL_RELEASE"):
        env["SURFACE_LOCAL_RELEASE"] = release

    def cli(*command):
        sp.run([args.sdk, *command], cwd=app if app.is_dir() else home, env=env, check=True, timeout=90)

    cli("init", app, "--hybrid")
    cli("plugin", "add", "device", "files", "text-to-speech")
    shutil.copyfile(HERE / "runtime/web-plugins/index.php", app / "public/index.php")
    config = app / "surface.web.json"
    settings = json.loads(config.read_bytes())
    for mode in ("web", "hybrid"):
        config.write_text(json.dumps(dict(settings, mode=mode, native=ROUTES)))
        cli("build", app, home / mode)
        require(sha(home / mode / "lib/libphp.so") == sha(args.sdk.parent / "lib/libphp.so"),
                "The application with native plugins must retain the SDK's libphp")
        require({item.name for item in (home / mode / "lib/plugins").iterdir()} ==
                {"libsurface_plugin_" + name + ".so" for name in ("device", "files", "text_to_speech")},
                "Wrong Web plugin libraries")
    shutil.rmtree(app)
    (home / "fixture").touch()
    (home / "mode").write_text("ok")
    (home / "bin").mkdir()
    for name in ("bash", "dirname"):
        (home / "bin" / name).symlink_to(shutil.which(name))
    for script, name in [("web-plugins.py", "zenity"), ("linux-actions.py", "espeak-ng")]:
        helper = home / "bin" / name
        shutil.copyfile(HERE / script, helper)
        helper.chmod(0o700)
    cases = {}
    report = {"host": platform.platform(), "command": sys.argv, "tests": cases,
              "input": {str(p.relative_to(home)): sha(p) for p in [
                  home / "web/surface-web.bin", home / "web/app/public/index.php", home / "hybrid/surface.bin",
                  home / "web/lib/libphp.so", home / "hybrid/lib/libphp.so",
                  *sorted((home / "web/lib/plugins").glob("*.so")), home / "bin/espeak-ng", home / "bin/zenity"]}}
    for mode in ("web", "hybrid"):
        bundle = home / mode
        config = bundle / "app/surface.web.json"
        settings = json.loads(config.read_bytes())
        require(settings["native"] == ROUTES, "Lost configured allowlist")
        for action in ("disabled", "no-poll", "allowed", "crash", "restart"):
            routes = [] if action == "disabled" else [r for r in ROUTES if action != "no-poll" or not r.endswith(".poll")]
            config.write_text(json.dumps(dict(settings, native=routes)))
            key = mode + "/" + action
            try:
                cases[key] = {"status": "PASS", "checks": scenario(home, bundle, env, action)}
            except Exception as error:
                cases[key] = {"status": "FAIL", "reason": str(error)}
            print(key, cases[key], flush=True)
            (args.report / "results.json").write_text(json.dumps(report, indent=2) + "\n")
    return int(any(t["status"] != "PASS" for t in cases.values()))


if __name__ == "__main__":
    if Path(__file__).name == "zenity":
        picker()
        sys.exit(1)
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("sdk", type=Path)
    ap.add_argument("report", type=Path)
    args = ap.parse_args()
    args.sdk = args.sdk.resolve(strict=True)
    os.umask(0o077)
    args.report.mkdir(parents=True)
    with tempfile.TemporaryDirectory(prefix="bridge-") as work:
        sys.exit(run(args, Path(work)))
