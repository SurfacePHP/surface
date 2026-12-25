#!/usr/bin/python3
"""Exercise native desktop operations via the PHP SDK, isolated providers and an X11 display."""
import argparse
from contextlib import contextmanager
import hashlib
import json
import os
from pathlib import Path
import platform
import secrets
import shutil
import signal
import subprocess as sp
import sys
import tempfile
import time


HERE = Path(__file__).resolve().parent
PACKAGES = ("background-tasks", "ble", "calendar", "camera", "clipboard", "contacts", "device", "force-update",
            "location", "native-maps", "network", "notifications", "qr-scanner", "share", "shortcuts", "text-to-speech")
HELPERS = ("xdg-open", "xdg-email", "zenity", "notify-send", "nmcli", "espeak-ng", "ffmpeg")
UPDATE = "https://updates.example.invalid/download?build=43"
ID = "dev.surfacephp.actions"


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def fake_service(name):
    """Run in a child on a PATH with no real external services, mail or browser."""
    signal.alarm(8)
    home = Path.home()
    require((home / "fixture").is_file() and HERE == home / "bin", "Not a test service")
    action = os.environ["SURFACE_OPERATION_PROBE"]
    mode = (home / "mode").read_text()
    args = sys.argv[1:]
    with (home / "calls").open("a") as stream:
        print(json.dumps([name, mode, args]), file=stream)
    if mode == "failed" and name != "espeak-ng":
        return 1
    if name == "xdg-open":
        require(len(args) == 1, "Unexpected argument count")
        if not args[0].startswith("https://"):
            doc = Path(args[0])
            require(doc.parent.parent == home and doc.parent.stat().st_mode & 0o777 == 0o700,
                    "Unprotected exported document")
            shutil.copyfile(doc, home / doc.name)
    elif name == "nmcli":
        if args == ["-t", "-f", "CONNECTIVITY", "general"]:
            print(mode)
        elif args == ["-t", "-f", "TYPE,STATE,DEVICE", "device", "status"]:
            print("loopback:connected:lo\nethernet:disconnected:eth0")
            if mode != "none":
                print("wifi:connected:wlan0\nwireguard:connected:vpn0\nwifi:connected:wlan1")
        elif args[:4] == ["-g", "GENERAL.METERED", "device", "show"]:
            print("unknown" if mode == "unknown" else "yes (guessed)" if mode == "portal" and args[4] == "vpn0" else "no")
        else:
            return 2
    elif name == "ffmpeg":
        # Never open a video device. Only validate the external command's arguments.
        if args == ["-version"]:
            return int(mode == "missing")
        require(action == "camera" and args[6] == "v4l2" and args[7] == "-i" and args[8].startswith("/dev/video"),
                "Unexpected camera command")
        target = Path(args[-1])
        require(target.parent == home / "data" / ID and target.suffix == ".jpg", "Unexpected photo destination")
        if mode == "capture-error":
            return 1
        if mode == "empty":
            return 0
        if mode == "invalid":
            target.write_bytes(b"not a photo")
            return 0
        if mode == "truncated":
            data = (home / "small.jpg").read_bytes()
            target.write_bytes(data[:len(data) // 2])
            return 0
        require(mode == "ok", "Camera helper started without permission")
        if "-vf" in args:
            require(args[-2] == "scale='min(iw,640)':-2", "Incorrect thumbnail filter")
        shutil.copyfile(home / ("small.jpg" if "-vf" in args else "full.jpg"), target)
    elif name == "zenity":
        if "--question" in args:
            require(action.startswith("camera"), "Unexpected prompt")
            if mode == "no-display" or mode == "missing":
                return 1
            if mode == "cancel":
                print("GTK diagnostic from fixture", file=sys.stderr)
                return int(os.getenv("ZENITY_CANCEL", "1"))
            if mode == "timeout":
                return int(os.environ["ZENITY_TIMEOUT"])
            return 0
        require("--file-selection" in args, "Only a picker is expected")
        if mode == "cancel":
            print("Graphics diagnostic from fixture", file=sys.stderr)
            return int(os.getenv("ZENITY_CANCEL", "1"))
        if mode == "unavailable":
            return 1
        if mode == "timeout":
            require("--timeout=300" in args, "No picker timeout")
            return int(os.environ["ZENITY_TIMEOUT"])
        path = {"large": "large.bin", "malformed": "malformed", "ok": "sample.vcf" if action == "contacts" else "qr.png"}
        print(home / path[mode])
    elif name == "espeak-ng":
        require(args == ["--stdin", "-s", "210", "-v", "en-US"], "Wrong voice options")
        data = sys.stdin.read()
        require(data in ("Fixture Ω", "Replacement"), "Invalid text")
        with (home / "tts-pids").open("a") as f:
            print(os.getpid(), data, file=f)
        if mode == "failed":
            return 1
        sys.stderr.close()
        os.dup2(os.open(os.devnull, os.O_WRONLY), 2)
        signal.pause()
    return 0


def sha(path):
    with path.open("rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()


def until(check, seconds=8):
    stop = time.monotonic() + seconds
    while time.monotonic() < stop:
        result = check()
        if result:
            return result
        time.sleep(0.1)
    raise RuntimeError("Timeout waiting for the private display or window")


@contextmanager
def display(work, env):
    if not set(env["SURFACE_ACTIONS"].split(",")) & {"shortcuts", "clipboard"}:
        yield
        return
    number = next(i for i in range(141, 165) if not Path(f"/tmp/.X11-unix/X{i}").exists()
                  and not Path(f"/tmp/.X{i}-lock").exists())
    auth = work / "Xauthority"
    auth.touch(mode=0o600)
    env.update(DISPLAY=f":{number}", SURFACE_TEST_DISPLAY=f":{number}", XAUTHORITY=str(auth), GDK_BACKEND="x11")
    sp.run(["xauth", "-f", auth, "source", "-"], text=True, input=f"add :{number} . {secrets.token_hex(16)}\n",
           cwd=work, check=True)
    server = sp.Popen([os.getenv("SURFACE_TEST_XVFB", "Xvfb"), env["DISPLAY"], "-screen", "0", "1024x768x24",
                       "-auth", auth, "-nolisten", "tcp", "-noreset"], cwd=work, env=env)
    try:
        until(lambda: Path(f"/tmp/.X11-unix/X{number}").exists())
        require(server.poll() is None, "Private X server not running")
        yield
    finally:
        server.terminate()
        server.wait(timeout=10)


def shortcut(home, bundle, env, out):
    desktop = home / f"data/applications/surface-{ID}-read.desktop"
    contents = desktop.read_text()
    require("Name=Read Ω\n" in contents and f'Exec="{bundle}/surface" --surface-shortcut=read\n' in contents,
            "Shortcut name or launcher mismatch")
    sp.run(["desktop-file-validate", desktop], check=True)
    probe = HERE / "x11/target/debug/surface-x11-probe"
    sp.run(["cargo", "build", "--offline", "--locked", "--manifest-path", HERE / "x11/Cargo.toml",
            "--target-dir", HERE / "x11/target"], check=True, timeout=120)
    child = dict(env, SURFACE_OPERATION_PROBE="take", SURFACE_LAUNCH_SHORTCUT="ignored")

    def x(*args):
        return sp.check_output([probe, *args], env=child, timeout=5)

    with (out / "launcher.log").open("xb") as log:
        sp.run(["/usr/bin/gio", "launch", desktop], cwd=home, env=child, check=True, timeout=10, stdout=log, stderr=log)
        win = until(lambda: x("find", "SurfacePHP").decode().strip())
        try:
            x("focus", win)
            image = out / "shortcut.png"

            def readback():
                sp.run(["magick", "ppm:-", "-resize", "200%", image], input=x("shot", win), check=True, timeout=6)
                text = sp.check_output(["tesseract", image, "stdout", "--psm", "6"], text=True, timeout=6)
                return "take verified" in text.lower()

            until(readback)
        finally:
            x("close", win)
        until(lambda: not x("find", "SurfacePHP"))
    return desktop


def check_engines(home):
    lines = (home / "tts-pids").read_text().splitlines()
    orphan = False
    for line in lines:
        pid = int(line.split()[0])
        proc = Path(f"/proc/{pid}/cmdline")
        try:
            until(lambda: not proc.exists() or not proc.read_bytes(), seconds=1)
        except FileNotFoundError:
            pass
        except RuntimeError:
            if (b"\0" + bytes(home / "bin/espeak-ng") + b"\0") in proc.read_bytes():
                os.kill(pid, signal.SIGKILL)
                orphan = True
    require(not orphan, "Speech helper still active after application exit")
    return [line.split(" ", 1)[1] for line in lines]


def crash_speaking(home, bundle, env):
    marker = home / "speaking"
    settings = dict(env, SURFACE_OPERATION_PROBE="speech-crash")
    proc = sp.Popen([bundle / "surface", "--check"], env=settings, cwd=home,
                    stdin=sp.DEVNULL, stdout=sp.DEVNULL)
    try:
        until(lambda: marker.exists() and marker.read_text() == str(proc.pid), seconds=5)
        require(proc.poll() is None, "Host exited before interruption")
        pid = int((home / "tts-pids").read_text().splitlines()[-1].split()[0])
        require(bytes(home / "bin/espeak-ng") in Path(f"/proc/{pid}/cmdline").read_bytes().split(b"\0"),
                "Expected an active test helper")
    finally:
        proc.kill()
        proc.wait(timeout=5)
    require(proc.returncode == -signal.SIGKILL and check_engines(home) == ["Fixture Ω", "Fixture Ω"],
            "Interrupted engine lifecycle")


def verify(name, calls, home):
    sent = [args for service, mode, args in calls if mode == "ok"]
    if name == "native-maps":
        require(sent == [
            ["https://www.openstreetmap.org/?mlat=51.5&mlon=-0.125#map=17/51.5/-0.125"],
            ["https://www.openstreetmap.org/?mlat=51.5&mlon=-0.125#map=14/51.5/-0.125"],
            ["https://www.google.com/maps/dir/?api=1&destination=51.5,-0.125"],
            ["https://www.openstreetmap.org/search?query=A%26B+%2B+%CE%A9"],
        ], "Wrong pin, zoom, coordinates or encoded search")
    if name == "calendar":
        body = (home / "import.ics").read_bytes().decode()
        require(all(line + "\r\n" in body for line in [
            "BEGIN:VEVENT", "DTSTART:19700101T000001Z", "DTEND:19700101T010001Z", "SUMMARY:A\\nATTACH:bad",
            "LOCATION:123\\, Demo", "DESCRIPTION:Test\\; Ω", "END:VEVENT",
        ]) and sent[-1] == ["https://calendar.google.com/calendar/u/0/r/day/1970/01/01"], "Invalid calendar export")
    if name == "contacts":
        body = (home / "import.vcf").read_bytes().decode()
        require("FN:A\\, B\\; Ω\\nTEL:123\r\n" in body and "\r\nTEL:+15550100\r\nEMAIL:demo@example.invalid\r\n" in body,
                "Incorrect vCard export")
    if name == "force-update":
        require(sent == [[UPDATE]], "Did not open the configured URL exactly once after failure")
    if name == "notifications":
        require(sent == [["--", "--Urgent", "&lt;b&gt;Test &amp; Ω&lt;/b&gt;"]], "Missing argument separator or escaping")
    if name == "share":
        require(sent == [["--body", "Demo\n& Ω"], ["--attach", str(home / "File Ω.txt"), "--attach", str(home / "Other.txt")]],
                "Wrong share text or files")
    if name == "text-to-speech":
        require(len(sent) == 4 and check_engines(home) == ["Fixture Ω"] * 4 + ["Replacement"],
                "Wrong engine invocations")
    if name == "camera":
        require(not any(service == "zenity" and mode == "missing" for service, mode, _ in calls),
                "Asked for consent without an installed camera tool")
        photos = list((home / "data" / ID).glob("*.jpg"))
        if any(Path(f"/dev/video{i}").is_char_device() for i in range(32)):
            require(len(photos) == 2 and {sha(p) for p in photos} == {sha(home / f) for f in ("small.jpg", "full.jpg")},
                    "Wrong JPEG content or failed capture left files")
            for photo in photos:
                sp.run(["magick", photo, "null:"], check=True, timeout=10)
        else:
            require(not photos and all(service == "ffmpeg" and args == ["-version"] for service, _, args in calls),
                    "Expected camera unavailable without a device")


def run(args, home):
    packages = args.package or PACKAGES
    app = home / "Demo Ω"
    bundle = home / "Standalone Ω"
    env = dict(PATH=os.environ["PATH"], HOME=str(home), LANG="C.UTF-8", TZ="UTC", TMPDIR=str(home),
               XDG_DATA_HOME=str(home / "data"), XDG_CACHE_HOME=str(home / "cache"), XDG_CONFIG_HOME=str(home / "config"),
               DBUS_SESSION_BUS_ADDRESS="unix:path=" + str(home / "no-session"),
               DBUS_SYSTEM_BUS_ADDRESS="unix:path=" + str(home / "no-system"),
               COMPOSER_DISABLE_NETWORK="1", SURFACE_APP_ID=ID, SURFACE_ACTIONS=",".join(packages))
    if release := os.getenv("SURFACE_LOCAL_RELEASE"):
        env["SURFACE_LOCAL_RELEASE"] = release
    if args.cache:
        env["SURFACE_PLUGIN_CACHE"] = str(args.cache.resolve(strict=True))

    def cli(*command, **settings):
        sp.run([args.sdk, *command], env={**env, **settings}, cwd=app if app.is_dir() else home, check=True, timeout=120)

    cli("new", app)
    cli("plugin", "add", *packages)
    shutil.copyfile(HERE / "runtime/linux-actions/app.php", app / "app.php")
    shutil.copyfile(HERE / "runtime/operations.php", app / "operations.php")
    if "force-update" in packages:
        cli("build", app, home / "Unconfigured")
        for var, invalid in [
            ("SURFACE_APP_BUILD", "0"), ("SURFACE_APP_BUILD", "9223372036854775808"),
            ("SURFACE_APP_BUILD", "-1"), ("SURFACE_APP_BUILD", "1.1"),
            ("SURFACE_UPDATE_URL", "file:///tmp/invalid"), ("SURFACE_UPDATE_URL", "https://user@example.invalid"),
            ("SURFACE_UPDATE_URL", "http://example.invalid/"), ("SURFACE_UPDATE_URL", "https://example.invalid/\n"),
        ]:
            destination = home / "Rejected"
            bad = sp.run([args.sdk, "build", app, destination], env={**env, var: invalid}, timeout=45, cwd=app,
                         stdout=sp.PIPE, stderr=sp.STDOUT)
            require(bad.returncode and var.encode() in bad.stdout and not destination.exists(),
                    f"Failed to reject an invalid {var} without a partial build")
    cli("build", app, bundle, SURFACE_APP_BUILD="42", SURFACE_UPDATE_URL=UPDATE)
    config = bundle / "lib/plugins/force-update.json"
    if "force-update" in packages:
        require(json.loads(config.read_bytes()) == {"build": "42", "url": UPDATE}, "Wrong app update settings")
        require(not (home / "Unconfigured/lib/plugins/force-update.json").exists(), "Leaked update settings")
    else:
        require(not config.exists(), "Unexpected update settings in an app without the package")
    if "qr-scanner" in packages:
        shutil.copyfile(app / "vendor/surfacephp/qr-scanner/native/desktop/code.png", home / "qr.png")
    if "camera" in packages:
        # Re-encode an existing static fixture; no capture, microphone, or real FFmpeg.
        fixture = HERE.parent / "plugins/qr-scanner/native/desktop/code.png"
        if (home / "qr.png").exists():
            fixture = home / "qr.png"
        for file, width in (("small.jpg", 640), ("full.jpg", 800)):
            sp.run(["magick", fixture, "-resize", str(width), home / file], check=True, timeout=10)
    shutil.rmtree(app)
    (home / "fixture").touch()
    (home / "bin").mkdir()
    for helper in HELPERS:
        path = home / "bin" / helper
        shutil.copyfile(__file__, path)
        path.chmod(0o700)
    for name in ("bash", "dirname", "xclip"):
        tool = shutil.which(name)
        if tool:
            (home / "bin" / name).symlink_to(tool)
    (home / "sample.vcf").write_bytes("BEGIN:VCARD\r\nVERSION:3.0\r\nFN:A\\, B\\; \r\n Ω\r\n"
                                     "item1.TEL;TYPE=work:tel:+15550100\r\nEND:VCARD\r\n".encode())
    for file in ("File Ω.txt", "Other.txt", "malformed"):
        (home / file).write_text("fixture\n")
    with (home / "large.bin").open("xb") as f:
        f.truncate(25 * 1024 * 1024)
    env.update(PATH=str(home / "bin"), GSETTINGS_BACKEND="memory", GTK_A11Y="none", GIO_USE_VFS="local")
    tests = {}
    report = {"tests": tests, "host": platform.platform(), "command": sys.argv, "runnerSha256": sha(Path(__file__)),
              "caseSha256": sha(bundle / "app/app.php"), "operationsSha256": sha(bundle / "app/operations.php"),
              "runtimeSha256": sha(bundle / "surface.bin"),
              "libraries": {f.name: sha(f) for f in (bundle / "lib/plugins").glob("*.so")}}
    with display(home, env):
        for name in packages:
            item = tests[name] = {"status": "NOT_RUN", "checks": []}
            (home / "calls").write_text("")
            (home / "mode").write_text("ok")

            def check(action, target=bundle, graphical=True):
                settings = dict(env, SURFACE_OPERATION_PROBE=action)
                if name == "force-update":
                    settings.update(SURFACE_APP_BUILD="999", SURFACE_UPDATE_URL="https://other.example.invalid/")
                if not graphical:
                    settings.pop("DISPLAY", None)
                result = sp.run([target / "surface", "--check"], env=settings, cwd=home, stdin=sp.DEVNULL,
                                stdout=sp.PIPE, stderr=sp.STDOUT, timeout=48)
                (args.report / (action + ".log")).write_bytes(result.stdout)
                require(result.returncode == 0, f"{action}: exited {result.returncode}")
                answer = json.loads(result.stdout)["root"]["props"]["text"]
                require(answer == f"{action} verified", f"Unexpected {action} result")
                item["checks"].append(answer)

            try:
                if name == "clipboard":
                    check("clipboard-unavailable", graphical=False)
                    if not (home / "bin/xclip").exists():
                        raise FileNotFoundError("xclip is required for the private X11 clipboard")
                if name == "force-update":
                    check("no-update", home / "Unconfigured")
                if name == "text-to-speech":
                    check("speech-exit")
                    require(check_engines(home) == ["Fixture Ω"], "Engine entry missing")
                    crash_speaking(home, bundle, env)
                    item["checks"].append("Engine terminated on SIGKILL")
                if name == "camera":
                    check("camera-unavailable")
                    if any(Path(f"/dev/video{i}").is_char_device() for i in range(32)):
                        check("camera")
                else:
                    check(name)
                if name == "background-tasks":
                    check("drain")
                if name == "shortcuts":
                    link = shortcut(home, bundle, env, args.report)
                    item["checks"].append("GIO launch, delivered once")
                    check("remove")
                    require(not link.exists(), "Shortcut retained on disk")
                if name == "clipboard":
                    require(sp.check_output(["xclip", "-selection", "clipboard", "-out"], env=env, timeout=3) == b"Overwrite",
                            "Clipboard mismatch in another process")
                calls = [json.loads(line) for line in (home / "calls").read_text().splitlines()]
                item["helperCount"] = len(calls)
                (args.report / (name + "-providers.json")).write_text(
                    json.dumps(calls, ensure_ascii=False, indent=2).replace(str(home), "$HOME") + "\n")
                verify(name, calls, home)
                item["status"] = "PASS"
            except Exception as error:
                item.update(status="BLOCKED" if isinstance(error, FileNotFoundError) else "FAIL", reason=str(error))
            print(name, item, flush=True)
            (args.report / "results.json").write_text(json.dumps(report, indent=2) + "\n")
    return int(any(t["status"] != "PASS" for t in tests.values()))


if __name__ == "__main__":
    if Path(__file__).name in HELPERS:
        sys.exit(fake_service(Path(__file__).name))
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("sdk", type=Path)
    parser.add_argument("report", type=Path)
    parser.add_argument("--package", action="append", choices=PACKAGES)
    parser.add_argument("--cache", type=Path, help="Development build of the Linux libraries")
    args = parser.parse_args()
    args.sdk = args.sdk.resolve(strict=True)
    args.report = args.report.resolve()
    os.umask(0o077)
    args.report.mkdir(parents=True)
    with tempfile.TemporaryDirectory(prefix="surface-actions-") as folder:
        sys.exit(run(args, Path(folder)))
