#!/usr/bin/env python3
"""Exercise both pairing paths with actual launchers, an isolated emulator and a real SDK worker."""
import argparse
from contextlib import contextmanager
import hashlib
from http.server import BaseHTTPRequestHandler, HTTPServer
import json
import os
from pathlib import Path
import platform
import re
import shutil
import subprocess as sp
import sys
import tempfile
import threading
import time
from urllib.parse import urlencode

from android_build import verify_installed


TESTS = Path(__file__).resolve().parent
CLIENTS = {"go": "dev.surfacephp.go", "dev": "dev.surfacephp.client", "custom": "dev.surfacephp.custom"}
EXTERNAL = "third-dev"


def digest(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


class Upgrade(BaseHTTPRequestHandler):
    """Simulate an incompatible SDK without recording headers or changing the real protocol."""
    def do_POST(self):
        self.send_response(426)
        self.send_header("Surface-Preview-Protocol", "9")
        self.send_header("Content-Length", "0")
        self.end_headers()

    def log_message(self, *args):
        pass


def camera_frame(stream, image, uri):
    """Render surface dev's actual terminal QR, with no token in a process argument."""
    rows = []
    for raw in stream:
        line = re.sub(r"\x1b\[[0-9;]+m", "", raw.decode().rstrip("\r\n"))
        if line.startswith("Android USB:"):
            break
        if not line or set(line) - set("█▄▀ ") or len(rows) > 256:
            raise RuntimeError("Expected ANSIUTF8 pairing code; install qrencode")
        for white in ("█▀", "█▄"):
            rows.append(bytes(255 if c in white else 0 for c in line))
    width = len(rows[0])
    if not all(len(row) == width for row in rows):
        raise RuntimeError("Uneven terminal QR rows")
    pgm = f"P5\n{width} {len(rows)}\n255\n".encode() + b"".join(rows)
    # The API 35 emulator presents the left square of the landscape image
    # to the portrait rear camera; keep the whole code inside its viewfinder.
    sp.run(["magick", "pgm:-", "-sample", "500%", "-gravity", "center", "-background", "white",
            "-extent", "720x720", "-gravity", "west", "-extent", "1280x720", "-type", "TrueColor",
            "PNG24:" + str(image)], input=pgm, check=True)
    if sp.check_output(["zbarimg", "--quiet", "--raw", image], stderr=sp.DEVNULL).decode().strip() != uri:
        raise RuntimeError("Camera image did not contain the pairing URI")


@contextmanager
def preview(sdk, work, source=None, entry=None):
    project = work / "preview"
    home = work / "home"
    home.mkdir()
    project.mkdir()
    if source:
        shutil.copytree(source / "vendor", project / "vendor")
        shutil.copyfile(source / "composer.json", project / "composer.json")
    if entry is None:
        entry = TESTS / ("runtime/third-party/app.php" if source else "runtime/pairing/app.php")
    else:
        shutil.copyfile(TESTS / "runtime/operations.php", project / "operations.php")
    (project / "app.php").write_bytes(entry.read_bytes())
    env = dict(HOME=str(home), PATH=os.environ["PATH"], TMPDIR=str(work), LANG="C.UTF-8")
    with (work / "server.log").open("wb") as log:
        server = sp.Popen([sdk, "dev", project, "--port", "8765"], cwd=home, env=env,
                          stdout=sp.PIPE, stderr=log, stdin=sp.DEVNULL)
        try:
            url = server.stdout.readline().decode().strip().removeprefix("Surface Go: ")
            token = server.stdout.readline().decode().strip().removeprefix("Pairing token: ")
            if url != "http://127.0.0.1:8765" or not re.fullmatch(r"[a-zA-Z0-9_-]{43}", token):
                raise RuntimeError("Expected an unused port 8765 and a working surface dev")
            (work / "token").write_text(token)
            uri = "surfacego://connect?" + urlencode({"server": url, "token": token})
            image = work / "camera.png"
            camera_frame(server.stdout, image, uri)
            with HTTPServer(("127.0.0.1", 0), Upgrade) as wrong:
                thread = threading.Thread(target=wrong.serve_forever, daemon=True)
                thread.start()
                try:
                    yield dict(SURFACE_PAIRING_WORK=str(work), SURFACE_ANDROID_CAMERA_IMAGE=str(image),
                               SURFACE_PROTOCOL_TEST_PORT=str(wrong.server_port), SURFACE_PREVIEW_PID=str(server.pid))
                finally:
                    wrong.shutdown()
                    thread.join(timeout=5)
        finally:
            server.terminate()
            try:
                server.wait(timeout=8)
            except sp.TimeoutExpired:
                server.kill()
                server.wait()


def installed_suite(args):
    """Optionally run the standalone Device probe in the same disposable AVD."""
    status = 0
    if args.device_report:
        status = sp.run([sys.executable, TESTS / "android-native-suite.py", args.apps, args.device_report,
                         "--case", "device"]).returncode
    # The standalone probe stops and uninstalls its package. Each launcher
    # independently resets its data, and still runs if that probe failed.
    pairing = devices(args)
    return int(bool(status or pairing))


def devices(args):
    def adb(*cmd):
        return sp.check_output(["adb", "-P", "5038", "-s", "emulator-5560", *cmd], timeout=35)

    if (os.getenv("ANDROID_SERIAL") != "emulator-5560" or os.getenv("ADB_SERVER_PORT") != "5038"
            or os.getenv("SURFACE_ANDROID_EPHEMERAL") != "1" or adb("shell", "getprop", "ro.kernel.qemu").strip() != b"1"):
        raise RuntimeError("Pairing tests require the private emulator")
    for kind in ["wifi", "data"]:
        adb("shell", "svc", kind, "disable")
    builds = json.loads(args.manifest.read_bytes())
    host = Path(os.environ["SURFACE_PAIRING_WORK"])
    project = host / "preview"
    entry = TESTS / ("runtime/third-party/app.php" if args.client == [EXTERNAL] else "runtime/pairing/app.php")
    template = entry.read_text()
    cases = {}
    report = {"host": platform.platform(), "device": adb("shell", "getprop", "ro.build.fingerprint").decode().strip(),
              "sdk": (args.sdk.parent / "sdk-version").read_text().strip(), "sdkSha256": digest(args.sdk),
              "serverSha256": digest(args.sdk.parent / "preview-server.php"),
              "testSha256": digest(TESTS / "android-pairing.php"), "projectSha256": digest(entry),
              "manifestSha256": digest(args.manifest),
              "cases": cases}
    args.evidence.mkdir(parents=True)
    for name in args.client or CLIENTS:
        app = "dev.surfacephp.external" if name == EXTERNAL else CLIENTS[name]
        apk = args.apps / (name + ".apk")
        if builds[name]["status"] != "PASS" or builds[name]["id"] != app or digest(apk) != builds[name]["apkSha256"]:
            raise RuntimeError("Unverified client: " + name)
        for method in args.method or ["qr", "manual", "protocol"]:
            case = name + "-" + method
            folder = args.evidence / case
            folder.mkdir()
            temp = host / case
            temp.mkdir()
            env = dict(os.environ, SURFACE_ANDROID_TEST_ARTIFACTS=str(temp), SURFACE_PAIRING_METHOD=method)
            print("Testing", case, flush=True)
            (project / "restart.tmp").unlink(missing_ok=True)
            (project / "worker.tmp").unlink(missing_ok=True)
            (project / "app.php").write_text(template.replace("pairing-count", case))
            adb("logcat", "-c")
            start = time.monotonic()
            cmd = ["php", TESTS / "android-pairing.php", "--serial", "emulator-5560", "--port", "5038",
                   "--apk", apk, "--package", app, "--reset-data"]
            try:
                # PHP and its OCR/ADB subprocesses may reopen stdout independently.
                with (folder / "test.log").open("ab") as log:
                    rc = sp.run(cmd, env=env, stdout=log, stderr=sp.STDOUT, timeout=200).returncode
                crashed = app.encode() in adb("logcat", "-b", "crash", "-d")
                installed = {}
                if not rc and not crashed:
                    installed = verify_installed(adb("shell", "dumpsys", "package", app).decode(), builds[name])
                # Keep the QR code and the token fields out of diagnostic artifacts.
                for key in ("initial", "connected", "incremented", "updated", "offline", "restored",
                            "restarted", "diagnostic", "returned", "mismatch", "pong", "denied", "retried"):
                    shot = temp / (key + ".png")
                    if shot.is_file() and (rc == 0 or key == "initial"):
                        shutil.copyfile(shot, folder / shot.name)
                if rc:
                    # Only retain error categories and image statistics, never camera pixels or user input.
                    data = adb("logcat", "-d", "-s", "CameraService", "Camera", "SurfacePHP", "AndroidRuntime")
                    facts = {"cameraEvents": data.count(b"Camera"), "errorEvents": data.count(b" E "),
                             "workerStarted": (project / "worker.tmp").exists(), "frames": {}}
                    for shot in sorted(temp.glob("*.png")):
                        ocr = sp.run(["tesseract", shot, "stdout", "--psm", "11"], capture_output=True).stdout.lower()
                        phrases = ("scan a qr", "cancel", "camera", "unavailable", "manually", "connected", "failed",
                                   "confirm", "pairing", "expired", "worker", "rebuild", "count", "missing", "android",
                                   "cannot", "code", "update", "protocol", "connect", "token", "ready", "counter")
                        stats = sp.check_output(["magick", shot, "-gravity", "center", "-crop", "640x640+0+0",
                                                 "-format", "%[fx:mean] %[fx:standard_deviation]", "info:"], text=True)
                        facts["frames"][shot.stem] = {"labels": [w for w in phrases if w.encode() in ocr],
                                                      "meanAndDeviation": stats}
                    (folder / "diagnostic.json").write_text(json.dumps(facts, indent=2) + "\n")
                cases[case] = {"status": "PASS" if rc == 0 and not crashed else "FAIL",
                               "exit": rc, "crash": crashed, "seconds": round(time.monotonic() - start, 2),
                               "apkSha256": builds[name]["apkSha256"], "logSha256": digest(folder / "test.log"), **installed}
            except sp.TimeoutExpired:
                cases[case] = {"status": "FAIL", "error": "Timed out"}
            except ValueError as exc:
                cases[case] = {"status": "FAIL", "error": str(exc)}
            finally:
                adb("shell", "am", "force-stop", app)
                adb("reverse", "--remove-all")
            print(case, cases[case]["status"], flush=True)
            (args.evidence / "results.json").write_text(json.dumps(report, indent=2) + "\n")
    return int(any(r["status"] != "PASS" for r in cases.values()))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for arg in ["sdk", "apps", "evidence"]:
        parser.add_argument(arg, type=Path)
    parser.add_argument("--client", action="append", choices=[*CLIENTS, EXTERNAL])
    parser.add_argument("--method", action="append", choices=["qr", "manual", "protocol"])
    parser.add_argument("--device-report", type=Path,
                        help="Run the Device APK before the complete pairing suite and save its separate report")
    parser.add_argument("--inside", action="store_true", help=argparse.SUPPRESS)
    args = parser.parse_args()
    os.umask(0o077)
    args.sdk = args.sdk.resolve()
    args.apps = args.apps.resolve(strict=True)
    args.manifest = args.apps / "results.json"
    if not args.manifest.exists():
        args.manifest = args.apps / "manifest.json"
    if not args.manifest.is_file():
        parser.error("Provide a test build directory or the kit's android directory with its manifest")
    source = None
    if EXTERNAL in (args.client or []):
        if args.client != [EXTERNAL] or args.method != ["manual"]:
            parser.error("Run --client third-dev --method manual separately; this fixture has no scanner")
        source = args.apps / "Проект third party"
        build = json.loads((args.apps / "build.json").read_bytes())
        if (digest(source / "vendor/acme/demo-echo/src/DemoEcho.php") != build["apiSha256"]
                or digest(TESTS / "runtime/third-party/app.php") != build["fixtureSha256"]):
            parser.error("Rebuild the third-party fixture with tests/third-party.py")
    if args.device_report:
        args.device_report = args.device_report.resolve()
        if (args.client or args.method or args.device_report.exists() or args.device_report == args.evidence.resolve()
                or not (args.apps / "device.apk").is_file() or args.manifest.name != "results.json"):
            parser.error("Use a fresh, separate Device report and the full set of built launchers")
    if args.inside:
        return installed_suite(args)
    if args.evidence.exists() or not (args.sdk.parent / "sdk-version").is_file():
        parser.error("Provide an installed SDK and a fresh evidence directory")
    with tempfile.TemporaryDirectory(prefix="surface-pairing-") as temp:
        work = Path(temp)
        with preview(args.sdk, work, source) as settings:
            env = dict(os.environ, SURFACE_ANDROID_TEST_WORK=str(work / "emulator"),
                       SURFACE_ANDROID_EPHEMERAL="1", **settings)
            result = sp.run(["bash", TESTS / "run-android-emulator.sh", "suite", sys.executable,
                             __file__, *sys.argv[1:], "--inside"], env=env)
            if args.evidence.exists():
                for path in (work / "emulator/emulator.log", work / "server.log"):
                    lines = path.read_text(errors="replace").splitlines()
                    if path.name == "emulator.log":
                        lines = [s for s in lines if re.search("camera|imagefile|playback", s, re.I)]
                    text = re.sub(r"[A-Za-z0-9_-]{43,}", "[redacted]", "\n".join(lines))
                    (args.evidence / path.name).write_text(text + "\n")
            return result.returncode


if __name__ == "__main__":
    sys.exit(main())
