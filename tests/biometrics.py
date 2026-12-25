#!/usr/bin/env python3
"""Test Linux Biometrics from PHP against a disposable D-Bus service, without a physical reader."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess as sp
import sys
import tempfile
import threading


HERE = Path(__file__).resolve().parent
NAME = "net.reactivated.Fprint"
MANAGER = NAME + ".Manager"
DEVICE = NAME + ".Device"
PATH = "/net/reactivated/Fprint/Device/0"


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def session(sdk, work):
    import dbus
    import dbus.service
    from dbus.mainloop.glib import DBusGMainLoop
    from gi.repository import GLib

    if not os.environ.get("DBUS_SESSION_BUS_ADDRESS") or Path.home() != work or not (work / ".test-home").is_file():
        raise RuntimeError("Use a disposable D-Bus session")
    DBusGMainLoop(set_as_default=True)
    bus = dbus.SessionBus()
    owner = dbus.service.BusName(NAME, bus=bus, do_not_queue=True)
    events = []

    class Manager(dbus.service.Object):
        @dbus.service.method(MANAGER, in_signature="", out_signature="o")
        def GetDefaultDevice(self):
            events.append("reader")
            return dbus.ObjectPath(PATH)

    class Device(dbus.service.Object):
        claimed = False
        checking = False
        mode = ""

        @dbus.service.method(DEVICE, in_signature="s", out_signature="as")
        def ListEnrolledFingers(self, user):
            assert user == ""
            events.append("fingers")
            return [] if self.mode == "empty" else ["right-index-finger"]

        @dbus.service.method(DEVICE, in_signature="s", out_signature="")
        def Claim(self, user):
            assert user == "" and not self.claimed
            events.append("claim")
            self.claimed = True

        @dbus.service.signal(DEVICE, signature="sb")
        def VerifyStatus(self, status, done):
            events.append(str(status))

        @dbus.service.method(DEVICE, in_signature="s", out_signature="")
        def VerifyStart(self, finger):
            assert self.claimed and not self.checking and finger == "any"
            events.append("start")
            if self.mode == "failure":
                raise dbus.exceptions.DBusException(NAME + ".Error.Internal")
            self.checking = True
            if self.mode != "timeout":
                self.VerifyStatus("verify-retry-scan", False)
                self.VerifyStatus("verify-" + self.mode, True)

        @dbus.service.method(DEVICE, in_signature="", out_signature="")
        def VerifyStop(self):
            assert self.claimed and self.checking
            self.checking = False
            events.append("stop")

        @dbus.service.method(DEVICE, in_signature="", out_signature="")
        def Release(self):
            assert self.claimed and not self.checking
            self.claimed = False
            events.append("release")

    manager = Manager(owner, "/net/reactivated/Fprint/Manager")
    reader = Device(owner, PATH)
    loop = GLib.MainLoop()
    thread = threading.Thread(target=loop.run, daemon=True)
    thread.start()
    project, bundle = work / "Biometric example", work / "Standalone"
    env = dict(os.environ, DBUS_SYSTEM_BUS_ADDRESS=os.environ["DBUS_SESSION_BUS_ADDRESS"])
    tools = work / "tools"
    tools.mkdir()
    zenity = tools / "zenity"
    zenity.write_text("""#!/bin/sh
case "$1:$2" in
  --question:--timeout=30) ;;
  *) exit 3 ;;
esac
case "$PROBE_CONFIRM" in
  cancel) exit "$ZENITY_CANCEL" ;;
  escape) exit "$ZENITY_ESC" ;;
  timeout) exit "$ZENITY_TIMEOUT" ;;
  error) exit 1 ;;
  confirm) exit 0 ;;
  *) exit 2 ;;
esac
""")
    zenity.chmod(0o700)
    env["PATH"] = str(tools) + os.pathsep + env["PATH"]
    sp.run([sdk, "new", project], env=env, check=True)
    sp.run([sdk, "plugin", "add", "biometrics"], cwd=project, env=env, check=True)
    shutil.copyfile(HERE / "runtime/biometrics/app.php", project / "app.php")
    shutil.copyfile(HERE / "runtime/operations.php", project / "operations.php")
    sp.run([sdk, "build", project, bundle], env=env, check=True)
    shutil.rmtree(project)
    print("SHA-256:", {p.name: digest(p) for p in (
        HERE / "biometrics.py", bundle / "app/app.php", bundle / "app/operations.php",
        bundle / "lib/plugins/libsurface_plugin_biometrics.so")}, flush=True)
    cases = [
        ("empty", "confirm", "Invalid", "Bad titles rejected"),
        ("absent", "confirm", "Unavailable", "Unavailable twice"),
        ("empty", "confirm", "Unavailable", "Unavailable twice"),
        ("match", "cancel", "Unlock", "Cancelled"),
        ("match", "escape", "Unlock", "Cancelled"),
        ("match", "timeout", "Failure", "Provider error"),
        ("match", "error", "Failure", "Provider error"),
        ("match", "confirm", "Unlock", "Match"),
        ("no-match", "confirm", "Unlock", "Cancelled"),
        ("failure", "confirm", "Failure", "Provider error"),
        ("disconnected", "confirm", "Failure", "Provider error"),
        ("unknown-error", "confirm", "Failure", "Provider error"),
        ("match", "confirm", "Unlock", "Match"),
    ]
    if os.environ.get("SURFACE_TEST_READER_TIMEOUT") == "1":
        cases.insert(-1, ("timeout", "confirm", "Failure", "Provider error"))
    failed = []
    for mode, prompt, cmd, expected in cases:
        events.clear()
        reader.mode = mode
        config = dict(env, SURFACE_OPERATION_PROBE=cmd, PROBE_CONFIRM=prompt)
        if mode == "absent":
            config["DBUS_SYSTEM_BUS_ADDRESS"] = "unix:path=" + str(work / "absent")
        result = sp.run([bundle / "surface", "--check"], env=config, cwd=work, capture_output=True, text=True, timeout=45)
        if cmd == "Invalid" or mode == "absent":
            trace = []
        elif mode == "empty":
            trace = ["reader", "fingers"] * 5
        else:
            trace = ["reader", "fingers"] * 2
            if prompt == "confirm":
                trace.extend(["claim", "start"])
                if mode != "failure":
                    if mode != "timeout":
                        trace.extend(["verify-retry-scan", "verify-" + mode])
                    trace.append("stop")
                trace.append("release")
        ok = not result.returncode and events == trace and not reader.claimed and not reader.checking
        if ok:
            ok = json.loads(result.stdout)["root"]["props"]["text"] == expected
        print(mode, prompt, cmd, expected, events, "PASS" if ok else "FAIL", flush=True)
        if not ok:
            failed.append((mode, prompt, cmd, result.stderr[-240:]))
    loop.quit()
    thread.join(3)
    if failed:
        raise RuntimeError(failed)


if __name__ == "__main__":
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("sdk", type=Path)
    ap.add_argument("--session", type=Path, help=argparse.SUPPRESS)
    ap.add_argument("--timeout", action="store_true", help="Also verify the 30-second native reader timeout")
    ap.add_argument("--cache", type=Path, help="Test a development build of the Linux plugin in this cache")
    args = ap.parse_args()
    sdk = args.sdk.resolve(strict=True)
    os.umask(0o077)
    if args.session:
        session(sdk, args.session)
    else:
        with tempfile.TemporaryDirectory(prefix="surface-biometric-") as folder:
            work = Path(folder)
            (work / ".test-home").touch()
            env = dict(HOME=folder, TMPDIR=folder, LANG="C.UTF-8", PATH=os.environ["PATH"],
                       COMPOSER_DISABLE_NETWORK="1", SURFACE_TEST_READER_TIMEOUT=str(int(args.timeout)))
            if release := os.getenv("SURFACE_LOCAL_RELEASE"):
                env["SURFACE_LOCAL_RELEASE"] = release
            if args.cache:
                env["SURFACE_PLUGIN_CACHE"] = str(args.cache.resolve(strict=True))
            sp.run(["dbus-run-session", "--", sys.executable, Path(__file__).resolve(), sdk, "--session", work],
                   env=env, cwd=work, check=True, timeout=150)
