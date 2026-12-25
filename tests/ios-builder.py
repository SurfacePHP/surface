#!/usr/bin/env python3
"""Verify the Apple SDK builder uses local sources, including a restored tree without Git."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess as sp
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[1]
REQUIRED = (
    "Cargo.toml", "Cargo.lock", "nsh-backend/Cargo.toml", "nsh-backend/src/lib.rs",
    "runtime/php_bridge.c", "runtime/build.rs", "runtime/ios_screen.m", "src/DevClient.php",
    "src/PreviewPlugins.php", "platform/apple/prepare-app.php", "platform/apple/plugins/SurfaceApplePlugin.h",
    "platform/apple/plugins/SurfaceApplePlugin.m", "platform/apple/plugins/select.php",
    "platform/apple/plugins/generate-registry.php", "scripts/mobile.php", "scripts/prepare-nsh.php",
    "scripts/build.php", "scripts/cli.php", "scripts/plugins.php", "examples/counter.php",
    "composer.json", "composer.lock", "autoload.php", "LICENSE", "NSH-LICENSE",
)


def verify(root, stage, work):
    stage.mkdir()
    sp.run(["bash", "platform/macos/stage-ios.sh", stage], cwd=root, check=True)
    output = stage / "ios-builder.tar.gz"
    with tarfile.open(output) as archive:
        entries = [entry for entry in archive if not entry.isdir()]
        for entry in entries:
            path = root / entry.name
            if not entry.isreg() or not path.resolve().is_relative_to(root) or path.is_symlink():
                raise ValueError("Unexpected builder entry: " + entry.name)
            if archive.extractfile(entry).read() != path.read_bytes():
                raise ValueError("Stale iOS builder source: " + entry.name)
        names = {entry.name for entry in entries}
        if len(entries) != len(names) or set(REQUIRED) - names:
            raise ValueError("Duplicate or missing sources: " + str(set(REQUIRED) - names))
        if any(".git" in name or "fixture" in name or "vendor/" in name or "target/" in name for name in names):
            raise ValueError("Unexpected local files")
        unpacked = stage / "source"
        archive.extractall(unpacked, members=entries, filter="data")
    env = dict(os.environ, CARGO_NET_OFFLINE="true", CARGO_TARGET_DIR=str(work / "target"))
    metadata = sp.check_output(["cargo", "metadata", "--format-version", "1", "--no-deps", "--locked"],
                               cwd=unpacked, env=env)
    version = json.loads(metadata)["packages"][0]["version"]
    if version != json.loads((ROOT / "scripts/component-versions.json").read_bytes())["sdk"]:
        raise ValueError("Wrong SDK version")
    generator = "platform/apple/plugins/generate-registry.php"
    registry = sp.check_output(["php", generator, "files", "device"], cwd=unpacked)
    if b"surface_plugin_files_call" not in registry or b"surface_plugin_device_call" not in registry:
        raise ValueError("Cannot generate registry from builder")
    if not os.access(stage / "build-ios.sh", os.X_OK):
        raise ValueError("Missing SDK launcher")
    digest = hashlib.sha256(output.read_bytes()).hexdigest()
    print(version, len(names), "files, SHA-256", digest, flush=True)
    return unpacked, digest


def main():
    with tempfile.TemporaryDirectory(prefix="apple-builder-") as temp:
        work = Path(temp)
        tree, first = verify(ROOT, work / "SDK one", work)
        shutil.copytree(ROOT / "platform/macos", tree / "platform/macos",
                        ignore=shutil.ignore_patterns("__pycache__", "target"))
        for name in ("scripts/auth.json", "platform/apple/.env.fixture", "nsh-backend/target/fixture.rs",
                     "platform/apple/plugins/fixture.key", "src/.fixture.php", "runtime/__pycache__/fixture.pyc"):
            dest = tree / name
            dest.parent.mkdir(exist_ok=True)
            dest.write_text("synthetic, exclude this file\n")
        _, second = verify(tree, work / "SDK two", work)
        if second != first:
            raise ValueError("Inconsistent output with same inputs")
        file = tree / "runtime/php_bridge.c"
        file.unlink()
        file.symlink_to(ROOT / "runtime/php_bridge.c")
        stage = work / "rejected"
        stage.mkdir()
        result = sp.run(["bash", "platform/macos/stage-ios.sh", stage], cwd=tree, capture_output=True)
        if not result.returncode or (stage / "ios-builder.tar.gz").exists():
            raise ValueError("Followed a symlink or left an incomplete builder")
        print("Current and restored sources, registry, metadata, cache exclusions and symlink rejection passed")


if __name__ == "__main__":
    main()
