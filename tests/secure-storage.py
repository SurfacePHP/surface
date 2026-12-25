#!/usr/bin/env python3
"""Exercise Secret Service with a fresh session bus, disposable keyring and two app IDs."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess as sp
import sys
import tempfile


def exercise(sdk, work):
    if not os.environ.get("DBUS_SESSION_BUS_ADDRESS") or Path.home() != work or not (work / ".test-home").is_file():
        raise RuntimeError("Refusing to use a login keyring")
    project = work / "Test project"
    bundle = work / "Standalone"
    env = dict(os.environ, SURFACE_APP_ID="dev.surfacephp.teststorage")
    sp.run([sdk, "new", project], env=env, check=True)
    sp.run([sdk, "plugin", "add", "secure-storage"], cwd=project, env=env, check=True)
    fixture = Path(__file__).resolve().parent / "runtime/secure-storage/app.php"
    shutil.copyfile(fixture, project / "app.php")
    sp.run([sdk, "build", project, bundle], env=env, check=True)
    shutil.rmtree(project)
    app_id = bundle / "app-id"
    if app_id.read_text().strip() != env["SURFACE_APP_ID"]:
        raise ValueError("App identifier mismatch")
    daemon = sp.Popen(["gnome-keyring-daemon", "--foreground", "--unlock", "--components=secrets",
                       "--control-directory=" + str(work / "ring")], env=env, stdin=sp.PIPE, stdout=sp.DEVNULL)
    try:
        daemon.stdin.write(secrets.token_hex(32).encode())
        daemon.stdin.close()
        sp.run(["gdbus", "wait", "--session", "--timeout", "15", "org.freedesktop.secrets"], check=True, timeout=18)
        if daemon.poll() is not None or not (work / "data/keyrings/login.keyring").is_file():
            raise RuntimeError("Isolated keyring was not initialized")
        lib = bundle / "lib/plugins/libsurface_plugin_secure_storage.so"
        print("Fixture:", hashlib.sha256(fixture.read_bytes()).hexdigest(), "plugin:",
              hashlib.sha256(lib.read_bytes()).hexdigest(), flush=True)
        for op, expected, different in [
            ("unavailable", "Unavailable", False), ("create", "Created", False), ("absent", "Isolated", True),
            ("remove", "Removed", False), ("absent", "Isolated", False),
        ]:
            app_id.write_text(env["SURFACE_APP_ID"] + (".other" if different else "") + "\n")
            child = dict(env, SURFACE_STORAGE_PROBE=op)
            if op == "unavailable":
                child["DBUS_SESSION_BUS_ADDRESS"] = "unix:path=" + str(work / "unavailable")
            r = sp.run([bundle / "surface", "--check"], env=child, timeout=20, text=True, stdout=sp.PIPE)
            if r.returncode or "Storage result: " + expected not in r.stdout:
                raise ValueError(f"{op} did not return {expected}; exit {r.returncode}, "
                                 f"marker: {[s[:90] for s in r.stdout.splitlines() if 'Storage result:' in s]}")
            print(op, expected, flush=True)
    finally:
        if daemon.poll() is None:
            daemon.terminate()
            try:
                daemon.wait(timeout=8)
            except sp.TimeoutExpired:
                daemon.kill()
                daemon.wait()


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("sdk", type=Path)
    parser.add_argument("--session", type=Path, help=argparse.SUPPRESS)
    args = parser.parse_args()
    sdk = args.sdk.resolve(strict=True)
    os.umask(0o077)
    if args.session:
        exercise(sdk, args.session)
    else:
        with tempfile.TemporaryDirectory(prefix="surface-secret-service-") as directory:
            work = Path(directory)
            (work / ".test-home").touch()
            for sub in ("data", "run", "ring", "cache", "config"):
                (work / sub).mkdir(mode=0o700)
            env = dict(HOME=directory, PATH=os.environ["PATH"], LANG="C.UTF-8", TMPDIR=directory,
                       XDG_CONFIG_HOME=str(work / "config"), XDG_DATA_HOME=str(work / "data"),
                       XDG_CACHE_HOME=str(work / "cache"), XDG_RUNTIME_DIR=str(work / "run"),
                       COMPOSER_DISABLE_NETWORK="1")
            if release := os.environ.get("SURFACE_LOCAL_RELEASE"):
                env["SURFACE_LOCAL_RELEASE"] = release
            sp.run(["dbus-run-session", "--", sys.executable, Path(__file__).resolve(), sdk, "--session", work],
                   env=env, check=True, cwd=directory, timeout=150)
