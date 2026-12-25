#!/usr/bin/env python3
"""Check the current plugin sources locally. A cross build never counts as a native host test."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import platform
import re
import shutil
import subprocess
import sys
import time


ROOT = Path(__file__).resolve().parents[1]
TARGETS = {
    "windows": ("x86_64-pc-windows-gnullvm", "build", "windows/x64"),
    "macos": ("aarch64-apple-darwin", "check", "macos/arm64"),
    "macos-x64": ("x86_64-apple-darwin", "check", "macos/x86_64"),
    "linux": ("x86_64-unknown-linux-gnu", "test", "linux"),
}


def digest(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def sources(package, os_name):
    files = {}
    for base in (package, package / "native", package / "native/desktop", package / "native" / os_name):
        for parent, dirs, entries in os.walk(base):
            # Never walk the Cargo caches just to discard their files.
            dirs[:] = [d for d in dirs if d not in ("target", ".git")] if base.parent == package / "native" else []
            for name in entries:
                path = Path(parent) / name
                if path.suffix in (".toml", ".lock", ".rs", ".m", ".c", ".h", ".sh") and path.is_file():
                    files[str(path.relative_to(package))] = digest(path)
    return hashlib.sha256(json.dumps(files, sort_keys=True).encode()).hexdigest()


def build(package, args, target, env):
    triple, action, cache = TARGETS[target]
    os_name = target.split("-")[0]
    plugin = json.loads((package / "composer.json").read_bytes())["extra"]["surfacephp"].get("plugin")
    src = package / "native" / os_name
    manifest = (src if (src / "Cargo.toml").is_file() else package) / "Cargo.toml"
    if not plugin or not (src.is_dir() or manifest.is_file()):
        return {"status": "N/A", "reason": "No separate desktop library for this platform"}
    item = {"sourceSha256": sources(package, os_name), "target": triple}
    if not manifest.is_file():
        if os_name != "macos" or not (src / "build.sh").exists():
            raise RuntimeError(f"Expected a build script or a Rust manifest for {package.name}")
        return {**item, "status": "BLOCKED", "reason": "Requires macOS SDK and Xcode to build Objective-C bridge"}
    command = ["cargo", action, "--locked", "--offline", "--manifest-path", str(manifest),
               "--target-dir", str(args.target_dir), "--target", triple]
    if action == "build":
        command.append("--release")
    if action == "test":
        command.extend(["--", "--test-threads=1"])
    log = args.output / f"{target}-{package.name}.log"
    start = time.monotonic()
    with log.open("xb") as stream:
        status = subprocess.run(command, env=env, stdout=stream, stderr=subprocess.STDOUT, timeout=1200).returncode
    item.update(command=command, log=log.name, exit=status, logSha256=digest(log), seconds=round(time.monotonic()-start, 3))
    if status:
        return {**item, "status": "FAIL"}
    if os_name == "windows":
        if not re.fullmatch("[a-z][a-z0-9_]*", plugin):
            raise RuntimeError("Invalid plugin ID")
        name = "surface_plugin_" + plugin + ".dll"
        path = args.target_dir / triple / "release" / name
        symbols = subprocess.check_output(["llvm-readobj", "--coff-exports", path], text=True, env=env)
        exports = set(re.findall(r"Name: (surface_plugin_\w+)", symbols))
        required = {"surface_plugin_" + part for part in ["id", "abi_version", "call", "free"]}
        if "COFF-x86-64" not in symbols or not required <= exports:
            raise RuntimeError("Wrong PE architecture or missing exports: " + str(required - exports))
        destination = args.output / cache / name
        destination.parent.mkdir(exist_ok=True, parents=True)
        shutil.copyfile(path, destination)
        item.update(library=name, librarySha256=digest(destination), exports=sorted(exports))
    return {**item, "status": "PASS", "level": {"test": "unit", "check": "type check", "build": "build"}[action]}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path)
    parser.add_argument("--target-dir", type=Path, required=True)
    parser.add_argument("--source", type=Path, default=ROOT / "plugins")
    parser.add_argument("--package", action="append")
    parser.add_argument("--platform", action="append", choices=TARGETS, required=True)
    args = parser.parse_args()
    os.umask(0o077)
    args.output.mkdir(parents=True)
    args.source = args.source.resolve()
    args.target_dir = args.target_dir.resolve()
    packages = sorted(p.parent for p in args.source.glob("*/composer.json"))
    if args.package:
        packages = [p for p in packages if p.name in args.package]
        if set(args.package) != {p.name for p in packages}:
            parser.error("Unknown package")
    if not packages:
        parser.error("No package manifests found")
    results = {}
    report = {"host": platform.platform(), "rustc": subprocess.check_output(["rustc", "-Vv"], text=True),
              "results": results}
    env = dict(os.environ, CARGO_NET_OFFLINE="true")
    if "windows" in args.platform:
        cc = "x86_64-w64-mingw32-clang"
        report["cc"] = subprocess.check_output([cc, "--version"], text=True)
        env.update(CARGO_TARGET_X86_64_PC_WINDOWS_GNULLVM_LINKER=cc,
                   CC_x86_64_pc_windows_gnullvm=cc, AR_x86_64_pc_windows_gnullvm="x86_64-w64-mingw32-ar")
    for target in args.platform:
        for package in packages:
            case = f"{target}/{package.name}"
            try:
                results[case] = build(package, args, target, env)
            except (OSError, RuntimeError, subprocess.SubprocessError) as e:
                results[case] = {"status": "FAIL", "reason": str(e)}
            (args.output / "results.json").write_text(json.dumps(report, indent=2) + "\n")
            print(case, results[case]["status"], flush=True)
    return int(any(r["status"] == "FAIL" for r in results.values()))


if __name__ == "__main__":
    sys.exit(main())
