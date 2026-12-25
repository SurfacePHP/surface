#!/usr/bin/env python3
"""Inspect the installed Linux runtime binaries and compare their glibc requirements."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess as sp


PROGRAMS = ("surface.bin", "surface-core.bin", "surface-native.bin", "surface-web.bin", "php.bin")


def require(value, message):
    if not value:
        raise RuntimeError(message)


def inspect(sdk):
    root = sdk.resolve().parent
    env = dict(LC_ALL="C", PATH=os.environ["PATH"], LD_LIBRARY_PATH=str(root / "lib"))
    result = {}
    for name in (*PROGRAMS, "lib/libphp.so", "surface-watch"):
        path = root / name
        if name == "surface-watch" and not path.exists():
            continue
        require(path.is_file() and not path.is_symlink(), f"Missing or linked runtime: {name}")
        if name != "lib/libphp.so":
            require(os.access(path, os.X_OK), "Not executable: " + name)
        sections = sp.check_output(["readelf", "-SW", path], text=True, env=env)
        dynamic = sp.check_output(["readelf", "-dW", path], text=True, env=env)
        versions = sp.check_output(["readelf", "-VW", path], text=True, env=env)
        deps = sp.check_output(["ldd", path], text=True, env=env)
        require("not found" not in deps, f"Unresolved dependency: {name}")
        required = re.findall(r"\bName: GLIBC_(\d+)\.(\d+)", versions)
        with path.open("rb") as stream:
            result[name] = {
                "bytes": path.stat().st_size,
                "sha256": hashlib.file_digest(stream, "sha256").hexdigest(),
                "glibc": max((int(a), int(b)) for a, b in required),
                "relr": "(RELR)" in dynamic and ".relr.dyn" in sections,
                "relrAbi": "GLIBC_ABI_DT_RELR" in versions,
                "stripped": ".symtab" not in sections and ".debug_info" not in sections,
                "embed": bool(re.search(r"^\s*libphp\.so", deps, re.M)),
            }
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("sdk", type=Path, help="Installed surface executable")
    parser.add_argument("--previous", type=Path)
    parser.add_argument("--output", type=Path)
    parser.add_argument("--require-relr", action="store_true")
    args = parser.parse_args()
    current = inspect(args.sdk)
    root = args.sdk.resolve().parent
    require("surface-watch" in current, "Missing watcher")
    for name, record in current.items():
        require(record["stripped"], f"Unstripped runtime: {name}")
        if record["relr"] or record["relrAbi"]:
            require(record["relr"] and record["relrAbi"], f"Inconsistent RELR tags: {name}")
        if args.require_relr and name.startswith("surface") and name.endswith(".bin"):
            require(record["relr"], f"No packed relocations in {name}")
    standalone_cli = not any(current[name]["embed"] for name in ("surface-web.bin", "php.bin"))
    require((root / "web-cli-only").is_file() == standalone_cli, "Unsafe Web export marker")
    result = {"current": current, "webCliOnly": standalone_cli}
    if args.previous:
        previous = result["previous"] = inspect(args.previous)
        baseline = max(r["glibc"] for r in previous.values())
        require(max(r["glibc"] for r in current.values()) <= baseline, "Higher glibc requirement")
        if any(r["relr"] for r in current.values()):
            require(baseline >= (2, 36), "RELR would raise the minimum glibc version")
        for name in sorted(previous.keys() & current.keys()):
            print(name, previous[name]["bytes"], "->", current[name]["bytes"])
    if args.output:
        with args.output.open("x") as file:
            json.dump(result, file, indent=2)
            file.write("\n")
    print("Verified ELF dependencies, stripping and Web marker. Packed relocations:",
          [k for k, item in current.items() if item["relr"]])


if __name__ == "__main__":
    main()
