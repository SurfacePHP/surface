#!/usr/bin/env python3
"""Exercise desktop plugins against isolated D-Bus portals; no real data or screen access."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import platform
import shutil
import subprocess as sp
import sys
import tempfile
import threading
import time


HERE = Path(__file__).resolve().parent
ROOT = "/org/freedesktop/portal/desktop"
PORTAL = "org.freedesktop.portal."
LOCATION, SCREEN = PORTAL + "Location", PORTAL + "Screenshot"


def sha(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def run_session(args, work):
    import dbus
    import dbus.service
    from dbus.mainloop.glib import DBusGMainLoop
    from gi.repository import GLib

    if (not os.environ.get("DBUS_SESSION_BUS_ADDRESS") or Path.home() != work
            or not (work / ".portal-fixture").is_file() or Path.cwd() != work):
        raise RuntimeError("Expected disposable bus, home and working directory")
    DBusGMainLoop(set_as_default=True)
    bus = dbus.SessionBus()
    owner = dbus.service.BusName(PORTAL + "Desktop", bus=bus, do_not_queue=True)
    sessions = {}
    pending = set()
    events = []

    def event(path, iface, signal, signature, *values):
        message = dbus.lowlevel.SignalMessage(path, iface, signal)
        message.append(*values, signature=signature)
        bus.send_message(message)

    def mode():
        return (work / "mode").read_text()

    def handle(sender, token, kind="request"):
        return f"{ROOT}/{kind}/{sender[1:].replace('.', '_')}/{token}"

    def owner_changed(name, old, new):
        if not new and name in pending:
            pending.remove(name)
            events.append("disconnect")

    bus.add_signal_receiver(owner_changed, "NameOwnerChanged", dbus.BUS_DAEMON_IFACE, dbus.BUS_DAEMON_NAME)

    def respond(path, value, payload, sender):
        status = {"cancel": 1, "error": 2}.get(value, 0)
        if value in ("shutdown", "timeout"):
            pending.add(sender)
            (work / "pending").touch()
        else:
            event(path, PORTAL + "Request", "Response", "ua{sv}", status, payload if not status else {})
        return dbus.ObjectPath(path)

    class Session(dbus.service.Object):
        @dbus.service.method(PORTAL + "Session", in_signature="", out_signature="")
        def Close(self):
            events.append("close")
            sessions.pop(self.object_path)
            self.remove_from_connection()

    class Portal(dbus.service.Object):
        @dbus.service.method(dbus.PROPERTIES_IFACE, in_signature="ss", out_signature="v")
        def Get(self, interface, prop):
            if prop != "version" or interface not in (SCREEN, LOCATION):
                raise ValueError("Unexpected property")
            return dbus.UInt32(2)

        @dbus.service.method(SCREEN, in_signature="sa{sv}", out_signature="o", sender_keyword="sender")
        def Screenshot(self, window, options, sender):
            assert not window and options["interactive"] and options["modal"]
            value = mode()
            events.append("screen:" + value)
            name = {"invalid": "bad.png", "oversize": "large.png"}.get(value, "Portal Ω.png")
            uri = "https://example.invalid/frame.png" if value == "remote" else (work / name).as_uri()
            return respond(handle(sender, options["handle_token"]), value, {"uri": uri}, sender)

        @dbus.service.method(LOCATION, in_signature="a{sv}", out_signature="o", sender_keyword="sender")
        def CreateSession(self, options, sender):
            assert options["accuracy"] == 5
            path = handle(sender, options["session_handle_token"], "session")
            assert path not in sessions
            sessions[path] = Session(owner, path)
            events.append("create")
            return dbus.ObjectPath(path)

        @dbus.service.method(LOCATION, in_signature="osa{sv}", out_signature="o", sender_keyword="sender")
        def Start(self, session, window, options, sender):
            assert session in sessions and not window
            value = mode()
            events.append("location:" + value)
            path = respond(handle(sender, options["handle_token"]), value, {}, sender)
            if value in ("valid", "invalid", "fraction", "badtime"):
                def fix(key, latitude):
                    event(ROOT, LOCATION, "LocationUpdated", "oa{sv}", key, {
                        "Latitude": latitude, "Longitude": -0.125, "Accuracy": 8.5,
                        "Altitude": 21.0, "Heading": -1.0, "Speed": -1.0, "Description": "Synthetic fix",
                        "Timestamp": dbus.Struct([dbus.UInt64(1700000000), dbus.UInt64(
                            {"fraction": 123456, "badtime": 1000000}.get(value, 0)
                        )], signature="tt"),
                    })
                fix(ROOT + "/unrelated", 12.0)
                fix(session, -99.0 if value == "invalid" else 51.5)
            return path

    desktop = Portal(owner, ROOT)
    loop = GLib.MainLoop()
    thread = threading.Thread(target=loop.run, daemon=True)
    thread.start()
    project, bundle = work / "Test", work / "Standalone"
    env = dict(os.environ, DBUS_SYSTEM_BUS_ADDRESS=os.environ["DBUS_SESSION_BUS_ADDRESS"],
               XDG_DATA_HOME=str(work / "data"), SURFACE_APP_ID="dev.surfacephp.portals")
    sp.run([args.sdk, "new", project], env=env, check=True)
    sp.run([args.sdk, "plugin", "add", "screenshots", "location"], cwd=project, env=env, check=True)
    shutil.copyfile(HERE / "runtime/portals/app.php", project / "app.php")
    shutil.copyfile(HERE / "runtime/operations.php", project / "operations.php")
    sp.run([args.sdk, "build", project, bundle], env=env, check=True)
    shutil.rmtree(project)
    original = work / "Portal Ω.png"
    shutil.copyfile(HERE.parent / "plugins/qr-scanner/native/desktop/code.png", original)
    original.chmod(0o644)
    (work / "bad.png").write_bytes(b"\x89PNG\r\n\x1a\ntruncated")
    with (work / "large.png").open("xb") as f:
        f.write(original.read_bytes())
        f.truncate(32 * 1024 * 1024 + 1)
    cases = ["screenshots", "location", "screen-valid", "screen-invalid", "screen-oversize", "screen-remote",
             "screen-cancel", "screen-error+valid", "screen-valid+cancel+error+invalid+valid",
             "location-valid", "location-cancel", "location-invalid", "location-error+valid",
             "location-valid+cancel+error+invalid+valid", "location-fraction+badtime+valid",
             "screen-shutdown", "location-shutdown"]
    if args.timeout:
        cases.extend(["location-timeout+valid", "screen-timeout+valid"])
    report = {"platform": platform.platform(), "cases": {}, "hashes": {f.name: sha(f) for f in [
        Path(__file__), bundle / "app/app.php", bundle / "app/operations.php", bundle / "surface.bin",
        *(bundle / "lib/plugins").glob("*.so"), original,
    ]}}
    for case in cases:
        events.clear()
        (work / "pending").unlink(missing_ok=True)
        data = work / "data" / case
        config = dict(env, SURFACE_OPERATION_PROBE=case, XDG_DATA_HOME=str(data))
        expected = []
        if "-" in case:
            kind, steps = case.split("-", 1)
            for step in steps.split("+"):
                if kind == "screen":
                    expected.append(f"screen:{step}")
                else:
                    expected.extend(["create", f"location:{step}", "close"])
                if step in ("shutdown", "timeout"):
                    expected.append("disconnect")
        outcome = report["cases"][case] = {"status": "FAIL", "expected": expected}
        start = time.monotonic()
        try:
            limit = 80 if "timeout" in case else 9
            process = sp.run([bundle / "surface", "--check"], env=config, cwd=work, capture_output=True, timeout=limit)
            (args.report / (case + ".log")).write_bytes(process.stderr + process.stdout)
            if pending:
                end = time.monotonic() + 1
                while pending and time.monotonic() < end:
                    time.sleep(0.02)
            if not process.returncode:
                answer = json.loads(process.stdout)["root"]["props"]["text"]
                if answer == f"{case} verified" and events == expected and not pending:
                    outcome.update(status="PASS", answer=answer)
        except sp.TimeoutExpired:
            outcome["failure"] = "Timed out waiting for a result"
        finally:
            outcome.update(events=events.copy(), seconds=round(time.monotonic() - start, 2))
            if "timeout" in case and not 59.9 <= outcome["seconds"] <= 65:
                outcome.update(status="FAIL", failure="Deadline mismatch")
            if "shutdown" in case and outcome["seconds"] > 4:
                outcome.update(status="FAIL", failure="Slow teardown")
            if list(data.rglob("*.png")):
                outcome.update(status="FAIL", failure="Retained application PNG")
            (args.report / "results.json").write_text(json.dumps(report, indent=2) + "\n")
            print(case, outcome["status"], events, flush=True)
    loop.quit()
    thread.join(3)
    return int(any(v["status"] != "PASS" for v in report["cases"].values()))


if __name__ == "__main__":
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("sdk", type=Path)
    p.add_argument("report", type=Path)
    p.add_argument("--session", type=Path, help=argparse.SUPPRESS)
    p.add_argument("--cache", type=Path)
    p.add_argument("--timeout", action="store_true")
    opts = p.parse_args()
    opts.sdk = opts.sdk.resolve(strict=True)
    opts.report = opts.report.resolve()
    os.umask(0o077)
    if opts.session:
        sys.exit(run_session(opts, opts.session))
    opts.report.mkdir(parents=True)
    with tempfile.TemporaryDirectory(prefix="surface-portals-") as folder:
        work = Path(folder)
        (work / ".portal-fixture").touch()
        env = dict(HOME=folder, TMPDIR=folder, PATH=os.environ["PATH"], LANG="C.UTF-8", COMPOSER_DISABLE_NETWORK="1")
        if opts.cache:
            env["SURFACE_PLUGIN_CACHE"] = str(opts.cache.resolve(strict=True))
        if release := os.getenv("SURFACE_LOCAL_RELEASE"):
            env["SURFACE_LOCAL_RELEASE"] = release
        cmd = ["dbus-run-session", "--", sys.executable, Path(__file__).resolve(),
               opts.sdk, opts.report, "--session", work]
        sys.exit(sp.run(cmd + (["--timeout"] if opts.timeout else []), cwd=work, env=env, timeout=320).returncode)
