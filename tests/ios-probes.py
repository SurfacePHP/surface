"""Compile local plugin sources and exercise them on a new disposable iOS Simulator."""
import argparse
import json
import os
from pathlib import Path
import platform
import plistlib
import re
import signal
import subprocess as sp
import sys
import tempfile
import time
import uuid

from apple_probe_sources import ROOT, digest, packages
import ios_simulator

HERE = Path(__file__).resolve().parent
COMMON = ROOT / "platform/apple/plugins"
PACKAGES = ("background-tasks", "camera", "force-update", "location", "screenshots", "shortcuts",
            "biometrics", "device", "network", "secure-storage")
FRAMEWORKS = ("UIKit", "CoreGraphics", "Foundation", "BackgroundTasks", "UserNotifications",
              "AVFoundation", "CoreLocation", "LocalAuthentication", "Network", "Security")
APP = "dev.surfacephp.probes"


def inputs(directory, report):
    sources = [COMMON / "SurfaceApplePlugin.m", HERE / "ios-probes.m"]
    files = [COMMON / "SurfaceApplePlugin.h", *sources, Path(__file__).resolve(), HERE / "apple_probe_sources.py",
             HERE / "ios_simulator.py"]
    for slug in PACKAGES:
        native = directory / slug / "native"
        entry = native / "apple-mobile/Plugin.m"
        if not entry.is_file():
            raise FileNotFoundError(f"Missing {entry}; restore the local package sources")
        sources.append(entry)
        files.extend([entry, *sorted(native.glob("*.h")), *sorted(entry.parent.glob("*.h"))])
        for include in re.findall(r'^#(?:include|import) "([^"]+)"', entry.read_text(), re.M):
            if not (entry.parent / include).is_file() and not (COMMON / include).is_file():
                raise FileNotFoundError(f"{slug}: missing {include}")
    report["inputSha256"] = {str(p): digest(p) for p in files}
    return sources


def simulator(runtimes, sdk):
    phones = {}
    for runtime in runtimes:
        if not runtime.get("isAvailable"):
            continue
        for model in runtime.get("supportedDeviceTypes", []):
            if model["name"].startswith("iPhone "):
                phones.setdefault(runtime["identifier"], model["identifier"])
    selected = ios_simulator.runtime(phones, sdk)
    return phones[selected], selected


def exercise(folder, sources, report):
    def run(*args, timeout=90, check=True):
        cmd = list(map(str, args))
        report["commands"].append(cmd)
        start = time.monotonic()
        try:
            return sp.run(cmd, check=check, stdout=sp.PIPE, text=True, timeout=timeout).stdout.strip()
        finally:
            report.setdefault("seconds", []).append(round(time.monotonic() - start, 3))

    def sim(*args, **kwargs):
        return run("xcrun", "simctl", *args, **kwargs)

    sdk = run(*ios_simulator.SDK_COMMAND)
    model, runtime = simulator(json.loads(sim("list", "runtimes", "-j"))["runtimes"], sdk)
    report.update(runtime=runtime, model=model, sdk=sdk, xcode=run("xcodebuild", "-version"), launches={})
    print(f"Simulator SDK {sdk}: {runtime}, {model}", flush=True)
    app = folder / "Probe.app"
    app.mkdir()
    (app / "Info.plist").write_bytes(plistlib.dumps(dict(
        CFBundleIdentifier=APP, CFBundleName="Probe", CFBundleVersion="17", CFBundleShortVersionString="1.0",
        CFBundlePackageType="APPL", CFBundleExecutable="Probe", MinimumOSVersion="17.0", UIDeviceFamily=[1],
        UILaunchScreen={}, NSCameraUsageDescription="Test camera availability", NSFaceIDUsageDescription="Test biometrics",
        NSLocationWhenInUseUsageDescription="Check a simulated location")))
    run("xcrun", "--sdk", "iphonesimulator", "clang", "-target", platform.machine() + "-apple-ios17.0-simulator",
        "-isysroot", run("xcrun", "--sdk", "iphonesimulator", "--show-sdk-path"), "-fobjc-arc", "-fblocks",
        "-I", COMMON, *sources, *(v for framework in FRAMEWORKS for v in ("-framework", framework)), "-o", app / "Probe")
    group = "SURFACEDEV." + APP
    entitlements = folder / "probe.plist"
    entitlements.write_bytes(plistlib.dumps({"application-identifier": group, "keychain-access-groups": [group]}))
    run("codesign", "--force", "--sign", "-", "--entitlements", entitlements, app)
    run("codesign", "--verify", "--strict", app)
    device = sim("create", "Surface-" + uuid.uuid4().hex, model, runtime)
    if not re.fullmatch(ios_simulator.UDID, device):
        raise RuntimeError("Unexpected identifier from simctl create")
    report["created"] = device
    try:
        sim("bootstatus", device, "-b", timeout=300)
        # The first install can spend minutes initializing a new simulator's
        # app services, even after bootstatus reports success.
        sim("install", device, app, timeout=300)
        installed = Path(sim("get_app_container", device, APP, "app"))
        if digest(installed / "Probe") != digest(app / "Probe"):
            raise RuntimeError("Different app installed on simulator")
        report["executable"] = digest(installed / "Probe")
        for stage in ("grant", "revoke", "grant-again"):
            sim("privacy", device, "revoke" if stage == "revoke" else "grant", "location", APP)
            if stage != "revoke":
                sim("location", device, "set", "52.5200,13.4050")
            report["commands"].append(["xcrun", "simctl", "launch", device, APP, stage])
            start = time.monotonic()
            try:
                ios_simulator.launch(device, APP, stage, attempts=report["launches"].setdefault(stage, []))
            finally:
                report["seconds"].append(round(time.monotonic() - start, 3))
            path = Path(sim("get_app_container", device, APP, "data")) / "Documents" / stage
            deadline = time.monotonic() + 100
            while not path.is_file():
                if time.monotonic() >= deadline:
                    raise RuntimeError("Timed out waiting for " + stage)
                time.sleep(0.5)
            result = path.read_text().strip()
            report["stages"][stage] = result
            if result != "PASS":
                raise RuntimeError(f"{stage}: {result}")
            print(stage, result, flush=True)
            sim("terminate", device, APP)
    finally:
        try:
            sim("shutdown", device, check=False)
        finally:
            sim("delete", device)
            report["deleted"] = device


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--plugins", type=Path, help="Trusted plugin root or vendor/surfacephp (default: kit or checkout)")
    parser.add_argument("--report", type=Path, help="New JSON report")
    parser.add_argument("--check-sources", action="store_true", help="Verify input files only; no simulator operations")
    args = parser.parse_args()
    if args.report and (args.report.exists() or args.report.is_symlink()):
        parser.error("Choose a new report")
    report = dict(host=platform.platform(), argv=sys.argv, packages=PACKAGES, commands=[], stages={},
                  status="NOT_RUN", level="analysis" if args.check_sources else "emulator")
    try:
        with packages(args.plugins, PACKAGES, report) as directory:
            sources = inputs(directory, report)
            if args.check_sources:
                print(len(PACKAGES), "local plugin sources verified; simulator not run")
            else:
                if sys.platform != "darwin":
                    raise FileNotFoundError("Native iOS probes require macOS with Xcode")
                with tempfile.TemporaryDirectory(prefix="SurfaceProbe-") as tmp:
                    exercise(Path(tmp), sources, report)
                if any(digest(Path(p)) != h for p, h in report["inputSha256"].items()):
                    raise RuntimeError("Probe input changed during simulator run")
        report["status"] = "PASS"
    except (Exception, KeyboardInterrupt) as error:
        report.update(status="BLOCKED" if isinstance(error, FileNotFoundError) else "FAIL", reason=str(error))
        print(report["status"], error, file=sys.stderr)
    finally:
        if args.report:
            args.report.parent.mkdir(exist_ok=True, parents=True)
            with args.report.open("x") as out:
                json.dump(report, out, indent=2)
                out.write("\n")
    return int(report["status"] != "PASS")


if __name__ == "__main__":
    os.umask(0o077)
    signal.signal(signal.SIGTERM, signal.default_int_handler)
    sys.exit(main())
