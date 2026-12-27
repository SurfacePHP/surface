#!/usr/bin/env python3
"""Run only inside tests/run-android-emulator.sh suite on a disposable emulator."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import platform
import subprocess as sp
import sys
import time

from android_build import verify_installed

TESTS = Path(__file__).resolve().parent
SERIAL, PORT = "emulator-5560", "5038"
APK_ARGS = ["--serial", SERIAL, "--port", PORT, "--apk"]
CASES = {
    "counter": ("counter", "gui", [*APK_ARGS, "{apk}", "--lifecycle"]),
    "device": ("device", "device", [*APK_ARGS, "{apk}"]),
    "native": ("native", "native", [*APK_ARGS, "{apk}"]),
    "todo": ("todo", "todo", [*APK_ARGS, "{apk}", "--package", "{app}", "--reset-data"]),
    "accessibility": ("window", "accessibility", [SERIAL, PORT, "{apk}"]),
    "window": ("window", "adaptive", [PORT, SERIAL, "{apk}", "window"]),
    "adaptive": ("adaptive", "adaptive", [PORT, SERIAL, "{apk}", "adaptive"]),
    "plugins": ("plugins", "device", [*APK_ARGS, "{apk}", "--package", "{app}"]),
    "go": ("go", "go", [*APK_ARGS, "{apk}"]),
    "intents": ("intents", "intents", [SERIAL, PORT, "{apk}"]),
    "features": ("features", "features", ["{apk}", "{provider}"]),
    "actions": ("actions", "actions", ["{apk}", "{provider}"]),
    "scan": ("actions", "actions", ["{apk}", "{provider}", "scan"]),
    "providers": ("intents", "providers", ["{apk}", "{provider}"]),
    "checks": ("checks", "checks", ["{apk}", "{provider}"]),
    "extensions": ("extensions", "extensions", ["{apk}", "{provider}"]),
    "storage": ("storage", "storage", ["{apk}"]),
    "admob": ("admob", "operations", ["{apk}", "admob"]),
    "biometrics": ("biometrics", "operations", ["{apk}", "biometrics"]),
    "third": ("third", "third-party", [*APK_ARGS, "{apk}"]),
}


def digest(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def adb(*args):
    return sp.check_output(["adb", "-P", PORT, "-s", SERIAL, *args], timeout=40)


def run(case, directory, builds, args):
    profile, script, cli = CASES[case]
    build = builds[profile]
    apk = args.apps / (profile + ".apk")
    app = build["id"]
    if build["status"] != "PASS" or digest(apk) != build["apkSha256"] or not app.startswith("dev.surfacephp."):
        raise RuntimeError(f"Invalid app or hash: {profile}")
    arguments = [arg.format(apk=apk, app=app, provider=args.provider) for arg in cli]
    runner = TESTS / f"android-{script}.php"
    cmd = ["php", str(runner), *arguments]
    adb("logcat", "-c")
    env = dict(os.environ, SURFACE_ANDROID_TEST_ARTIFACTS=str(directory))
    start = time.monotonic()
    try:
        # PHP children may independently open stdout and stderr. Append so their
        # file offsets cannot overwrite earlier observations in this test.
        with (directory / "test.log").open("ab") as log:
            limit = {"admob": 390, "actions": 425}.get(profile, 300)
            result = sp.run(cmd, env=env, stdout=log, stderr=sp.STDOUT, timeout=limit)
        crashes = adb("logcat", "-b", "crash", "-d")
        (directory / "crashes.txt").write_bytes(crashes)
        passed = result.returncode == 0 and app.encode() not in crashes
        installed = {}
        if passed:
            installed = verify_installed(adb("shell", "dumpsys", "package", app).decode(), build)
        if not passed:
            if case == "features":
                # Hosted reports retain only digests of the screenshots and
                # raw logs. Emit the failing sections without any event data.
                summary = directory / "observations.json"
                if summary.is_file():
                    failed = [name for name, row in json.loads(summary.read_bytes()).items()
                              if row["status"] == "FAIL"]
                    print("Failed NSH sections:", failed, flush=True)
            (directory / "failure.png").write_bytes(adb("exec-out", "screencap", "-p"))
        return {"status": "PASS" if passed else "FAIL", "command": cmd, "seconds": round(time.monotonic() - start, 2),
                "exit": result.returncode, "apkSha256": build["apkSha256"], "testSha256": digest(runner),
                "logSha256": digest(directory / "test.log"), **installed}
    finally:
        for package in [app] + (["dev.surfacephp.fixture"] if "{provider}" in cli else []):
            adb("shell", "am", "force-stop", package)
            if b"package:" + package.encode() in adb("shell", "pm", "list", "packages", package).splitlines():
                adb("uninstall", package)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("apps", type=Path)
    parser.add_argument("evidence", type=Path)
    parser.add_argument("--provider", type=Path)
    parser.add_argument("--case", action="append", choices=CASES)
    args = parser.parse_args()
    if (os.getenv("ANDROID_SERIAL") != SERIAL or os.getenv("ADB_SERVER_PORT") != PORT
            or os.getenv("SURFACE_ANDROID_EPHEMERAL") != "1" or not os.getenv("SURFACE_ANDROID_TEST_WORK")
            or adb("shell", "getprop", "ro.kernel.qemu").strip() != b"1"):
        parser.error("Use a private emulator in suite mode")
    cases = args.case or [name for name in CASES if name not in {"third", "scan"}]
    if "scan" in cases and not os.environ.get("SURFACE_ANDROID_CAMERA_IMAGE"):
        parser.error("The scan test requires the QR image from tests/android-qr.py")
    if "go" in cases and not Path(os.getenv("SURFACE_SDK", "")).is_file():
        parser.error("Set SURFACE_SDK to the installed CLI for the Go test")
    if any("{provider}" in CASES[name][2] for name in cases) and not (args.provider and args.provider.is_file()):
        parser.error("--provider is required for provider and camera tests")
    args.evidence.mkdir(parents=True)
    adb("shell", "svc", "wifi", "disable")
    adb("shell", "svc", "data", "disable")
    builds = json.loads((args.apps / "results.json").read_bytes())
    results = {}
    report = {"host": platform.platform(), "device": adb("shell", "getprop", "ro.build.fingerprint").decode().strip(),
        "providerSha256": digest(args.provider) if args.provider else None, "cases": results}
    if os.getenv("SURFACE_ANDROID_EXTENSION_CASE") and "extensions" in cases:
        report["extensionFilter"] = os.environ["SURFACE_ANDROID_EXTENSION_CASE"]
    if os.getenv("SURFACE_ANDROID_ACTIONS") and "actions" in cases:
        report["actionsFilter"] = os.environ["SURFACE_ANDROID_ACTIONS"]
    for case in cases:
        directory = args.evidence / case
        directory.mkdir()
        try:
            results[case] = run(case, directory, builds, args)
        except Exception as error:
            results[case] = {"status": "FAIL", "error": str(error)}
        (args.evidence / "results.json").write_text(json.dumps(report, indent=2) + "\n")
        print(case, results[case], flush=True)
    return int(any(v["status"] != "PASS" for v in results.values()))


if __name__ == "__main__":
    sys.exit(main())
