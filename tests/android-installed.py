#!/usr/bin/env python3
"""Bind an installed disposable-emulator package to an inspected APK."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess as sp

from android_build import verify_installed


def build_for(apk, package):
    """Accept a named app, a suite case, or a single-project build receipt."""
    report = json.loads((apk.parent / "results.json").read_bytes())
    if "android" in report and "app" in report:
        if report["name"] != apk.stem:
            raise ValueError("Unexpected single-project APK")
        item = {**report, "id": report["app"], "apkSha256": report["android"]}
    else:
        item = report.get("cases", report)[apk.stem]
        if item.get("status") != "PASS":
            raise ValueError("Missing successful build")
    with apk.open("rb") as stream:
        digest = hashlib.file_digest(stream, "sha256").hexdigest()
    if (digest != item["apkSha256"] or item["id"] != package
            or not isinstance(item.get("versionName"), str) or type(item.get("versionCode")) is not int):
        raise ValueError("APK differs from build receipt or has no version pin")
    return item


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("apk", type=Path)
    parser.add_argument("package")
    args = parser.parse_args()
    if (not re.fullmatch(r"dev\.surfacephp\.[a-z0-9.]+", args.package)
            or os.getenv("SURFACE_ANDROID_EPHEMERAL") != "1" or not os.getenv("SURFACE_ANDROID_TEST_WORK")
            or os.getenv("ADB_SERVER_PORT") != "5038"):
        parser.error("Use the isolated emulator test runner")
    build = build_for(args.apk, args.package)
    shell = ["adb", "-P", "5038", "-s", "emulator-5560", "shell"]
    if sp.check_output([*shell, "getprop", "ro.kernel.qemu"], timeout=10).strip() != b"1":
        parser.error("Expected a test emulator")
    dump = sp.check_output([*shell, "dumpsys", "package", args.package], text=True, timeout=15)
    actual = verify_installed(dump, build)
    print(json.dumps(dict(actual, id=args.package, apkSha256=build["apkSha256"])))


if __name__ == "__main__":
    main()
