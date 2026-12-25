#!/usr/bin/env python3
"""Exercise both PHP packagers with synthetic plugin libraries and inert Apple tools."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import platform
import plistlib
import shutil
import subprocess as sp
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
CAMERA = "NSCameraUsageDescription"
MIC = "NSMicrophoneUsageDescription"
LOC = "NSLocationUsageDescription"
WHEN = "NSLocationWhenInUseUsageDescription"
SPEECH = "NSSpeechRecognitionUsageDescription"
CONTACTS = "NSContactsUsageDescription"
BT = "NSBluetoothAlwaysUsageDescription"
NFC = "NFCReaderUsageDescription"


def stand_in(tool, args):
    # Fail if a command uses unsupported syntax, requests a real signature
    # or tries to write outside this synthetic SDK.
    path = Path(args[-1]).resolve(strict=True)
    if not path.is_relative_to(Path(os.environ["FIXTURE"])):
        raise ValueError(path)
    if tool == "codesign":
        if args[:-1] not in (["--force", "--sign", "-"], ["--verify", "--deep", "--strict"]):
            raise ValueError(args)
        return
    if path.name != "Info.plist":
        raise ValueError(path)
    if args[:-1] == ["-convert", "xml1"]:
        info = json.loads(path.read_bytes())
    else:
        info = plistlib.loads(path.read_bytes())
        op, key = args[:2]
        if op == "-remove" and len(args) == 3:
            del info[key]
        elif op in ("-insert", "-replace") and len(args) == 5 and (key in info) == (op == "-replace"):
            kind, value = args[2:4]
            info[key] = {"-string": str, "-json": json.loads, "-bool": lambda s: s == "YES"}[kind](value)
        else:
            raise ValueError(args)
    path.write_bytes(plistlib.dumps(info))


def check(condition, detail):
    if not condition:
        raise RuntimeError(detail)


def test(work, runtime):
    sdk = work / "sdk"
    sdk.mkdir()
    template = sdk / "Surface.app"
    app = template / "Contents"
    for folder in ("MacOS", "Resources/app", "Frameworks"):
        (app / folder).mkdir(parents=True)
    for file in ("plugins.php", "cli.php"):
        shutil.copyfile(ROOT / "scripts" / file, sdk / file)
    shutil.copyfile(ROOT / "platform/macos/package.php", sdk / "package.php")
    shutil.copyfile(ROOT / "platform/macos/Info.plist", app / "Info.plist")
    (sdk / "surface-core.bin").write_bytes(b"core")
    (app / "MacOS/surface.bin").write_bytes(b"full")
    for name in ("plutil", "codesign"):
        script = sdk / name
        shutil.copyfile(__file__, script)
        script.chmod(0o700)
    composer = sdk / "composer"
    composer.write_text('#!/bin/sh\ntouch "$FIXTURE/composer-invoked"\nexit 90\n')
    composer.chmod(0o700)
    if runtime is None:
        runtime = app / "Resources/sdk"
        (runtime / "vendor/composer").mkdir(parents=True)
        (runtime / "src").mkdir()
        for name in ("autoload.php", "vendor/autoload.php", "vendor/composer/autoload_real.php", "src/App.php"):
            (runtime / name).write_text("<?php // prebuilt " + name)
    runtime = runtime.resolve(strict=True)
    inputs = {name: hashlib.sha256((runtime / name).read_bytes()).hexdigest()
              for name in ("autoload.php", "vendor/autoload.php", "vendor/composer/autoload_real.php", "src/App.php")}
    print("Runtime files:", inputs, flush=True)
    cache = sdk / "plugins/macos" / platform.machine()
    cache.mkdir(parents=True)
    project = work / "Fixture Ω"
    (project / "vendor/composer").mkdir(parents=True)
    (project / "app.php").write_text("<?php")
    (project / ".env.local").write_text("fixture")
    env = dict(HOME=str(work), TMPDIR=str(work), FIXTURE=str(work), COMPOSER_DISABLE_NETWORK="1",
               PATH=str(sdk) + os.pathsep + os.environ["PATH"])
    count = 0

    def package(target, plugins, values, expected, forbidden=None):
        nonlocal count
        count += 1
        manifest = []
        ids = []
        for slug in plugins:
            item = json.loads((ROOT / "plugins" / slug / "composer.json").read_bytes())
            manifest.append(item)
            key = item.get("extra", {}).get("surfacephp", {}).get("plugin")
            if key:
                ids.append(key)
                (cache / f"libsurface_plugin_{key}.dylib").write_text("inert library")
        (project / "vendor/composer/installed.json").write_text(json.dumps({"packages": manifest}))
        bundle = work / f"Application {count}.app"
        if target == "macos":
            command = ["php", sdk / "package.php", template, project, bundle]
            plist = bundle / "Contents/Info.plist"
        else:
            bundle.mkdir()
            command = ["php", ROOT / "platform/apple/prepare-app.php", ROOT, bundle, project,
                       "iPhoneSimulator", "17.0", "18.0", runtime]
            plist = bundle / "Info.plist"
        proc = sp.run(command, env=env | values, cwd=work, capture_output=True, text=True)
        check(not (work / "composer-invoked").exists(), "Installed SDK attempted to invoke Composer")
        if forbidden:
            check(proc.returncode and forbidden in proc.stderr and not plist.exists(),
                  f"Expected rejection of {target} setting {forbidden}: {proc.stderr}")
            print(target, plugins, "rejected", forbidden, flush=True)
            return
        check(proc.returncode == 0, proc.stderr)
        info = plistlib.loads(plist.read_bytes())
        reasons = {key: value for key, value in info.items() if key.endswith("UsageDescription")}
        check(reasons.keys() == expected.keys(), f"{target} {plugins}: got {reasons}, expected {expected}")
        check(all(actual.strip() and (expected[key] is None or actual == expected[key])
                  for key, actual in reasons.items()), f"Unexpected descriptions: {reasons}")
        check(not list(bundle.rglob(".env.local")), "Bundled environment file")
        if target == "macos":
            libs = {p.name for p in bundle.rglob("*.dylib")}
            check(libs == {f"libsurface_plugin_{k}.dylib" for k in ids}, f"Unexpected plugins: {libs}")
            core = (bundle / "Contents/MacOS/surface.bin").read_bytes()
            check(core == (b"full" if {"speech", "charts"} & set(plugins) else b"core"), "Wrong runtime")
        else:
            actual = bundle / "surface-app"
            check(all(hashlib.sha256((actual / name).read_bytes()).hexdigest() == digest
                      for name, digest in inputs.items()), "Wrong staged PHP runtime")
            check(not (actual / "composer.lock").exists(), "Staged Composer build inputs")
            store = values.get("SURFACE_APP_STORE_ID") if "force-update" in plugins else None
            check(info.get("SurfaceAppStoreID") == store, "Unexpected App Store ID")
            refresh = "background-tasks" in plugins
            check(("fetch" in info.get("UIBackgroundModes", [])) == refresh, "Background execution mode")
            check(info.get("BGTaskSchedulerPermittedIdentifiers", []) ==
                  ([info["CFBundleIdentifier"] + ".refresh"] if refresh else []), "Background task registration")
        print(target, plugins, sorted(reasons), flush=True)

    reasons = {"SURFACE_MACOS_CAMERA_REASON": "Scan Ω", "SURFACE_MACOS_LOCATION_REASON": "Find me",
               "SURFACE_MACOS_MICROPHONE_REASON": "Record note"}
    all_mac = {CAMERA: "Scan Ω", LOC: "Find me", WHEN: "Find me", MIC: "Record note"}
    for plugins in ([], ["charts"], ["device"]):
        package("macos", plugins, reasons, {})
    package("macos", ["permissions"], {}, {})
    package("macos", ["permissions"], reasons, all_mac)
    package("macos", ["permissions"], {"SURFACE_MACOS_CAMERA_REASON": "Scan"}, {CAMERA: "Scan"})
    package("macos", ["speech"], {}, {MIC: None, SPEECH: None})
    package("macos", ["location", "ble", "camera"], {}, {LOC: None, WHEN: None, BT: None, CAMERA: None})
    package("macos", ["permissions", "location", "speech", "camera"], reasons, all_mac | {SPEECH: None})
    for name in reasons:
        package("macos", ["permissions"], {name: " \n "}, {}, name)
    ios = {CAMERA: "Scan Ω", MIC: "Record note", CONTACTS: "Choose"}
    settings = {"SURFACE_APPLE_" + key: value for key, value in ios.items()}
    package("ios", [], settings, {})
    package("ios", ["permissions"], {}, {})
    package("ios", ["permissions"], settings, ios)
    package("ios", ["camera", "permissions", "contacts", "qr-scanner"], settings, ios)
    for key in ios:
        package("ios", ["permissions"], {"SURFACE_APPLE_" + key: " \t"}, {}, key)
    for key, slug in [(BT, "ble"), (NFC, "nfc")]:
        package("ios", [slug], {}, {key: None})
        package("ios", [slug], {"SURFACE_APPLE_" + key: " "}, {}, key)
    radio = {BT: "Find a peripheral", NFC: "Read a tag"}
    package("ios", ["nfc", "ble"], {"SURFACE_APPLE_" + k: v for k, v in radio.items()}, radio)
    package("ios", [], {"SURFACE_APP_STORE_ID": "1234567890"}, {})
    package("ios", ["force-update"], {}, {})
    package("ios", ["force-update", "background-tasks"], {"SURFACE_APP_STORE_ID": "1234567890"}, {})
    for value in ("0", "-1", "123?ref=fixture", "４２", "9223372036854775808", "12\n"):
        package("ios", ["force-update"], {"SURFACE_APP_STORE_ID": value}, {}, "SURFACE_APP_STORE_ID")
    print(f"PASS {count} packaging checks; local plutil and codesign doubles only")


if __name__ == "__main__":
    if Path(sys.argv[0]).name in ("codesign", "plutil"):
        stand_in(Path(sys.argv[0]).name, sys.argv[1:])
    else:
        parser = argparse.ArgumentParser(description=__doc__)
        parser.add_argument("--php-sdk", type=Path, help="Production SDK PHP tree, including vendor/")
        args = parser.parse_args()
        with tempfile.TemporaryDirectory(prefix="apple-privacy-") as tmp:
            test(Path(tmp).resolve(), args.php_sdk)
