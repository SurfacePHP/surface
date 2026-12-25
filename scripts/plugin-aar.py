#!/usr/bin/env python3
"""Validate or reproduce a manifest-only plugin AAR from its local sources."""
import argparse
import json
import os
from pathlib import Path
import tempfile
from xml.etree import ElementTree
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo


def resources(root):
    files = [root / "AndroidManifest.xml"]
    if (root / "res").is_dir():
        files.extend(sorted(f for f in (root / "res").rglob("*") if f.is_file()))
    for path in files:
        if not path.is_file() or path.is_symlink() or not path.resolve().is_relative_to(root) or path.suffix != ".xml":
            raise ValueError(f"Unexpected resource: {path}")
        xml = ElementTree.parse(path)
        if path.name == "AndroidManifest.xml":
            sdk = xml.find("uses-sdk")
            if sdk is None or any(sdk.get("{http://schemas.android.com/apk/res/android}" + key) != "33"
                                  for key in ("minSdkVersion", "targetSdkVersion")):
                raise ValueError("Declare API 33 to avoid implicit legacy Android permissions")
        yield path.relative_to(root).as_posix(), path.read_bytes()


def check(root, write):
    root = root.resolve()
    meta = json.loads((root / "composer.json").read_bytes())["extra"]["surfacephp"]["android"]
    inputs = dict(resources(root))
    for name in meta["libraries"]:
        if Path(name).name != name or not name.endswith(".aar"):
            raise ValueError(f"Expected a resource AAR in {root}")
        if name in meta.get("generatedLibraries", ()):
            print(root.name, "app-specific manifest checked")
            continue
        target = root / name
        if target.is_symlink():
            raise ValueError(f"Refusing symlink: {target}")
        if target.is_file():
            with ZipFile(target) as old:
                if set(old.namelist()) - inputs.keys():
                    raise ValueError(f"Additional files in {target}; use the original build system")
        if write:
            with tempfile.TemporaryDirectory(dir=root) as staging:
                tmp = Path(staging) / name
                with ZipFile(tmp, "x") as aar:
                    for relative, data in inputs.items():
                        info = ZipInfo(relative, date_time=(2000, 1, 1, 0, 0, 0))
                        info.external_attr = 0o100644 << 16
                        info.create_system = 3
                        aar.writestr(info, data, compress_type=ZIP_DEFLATED, compresslevel=9)
                os.replace(tmp, target)
        with ZipFile(target) as aar:
            if len(aar.namelist()) != len(inputs) or {k: aar.read(k) for k in aar.namelist()} != inputs:
                raise ValueError(f"Stale resources: {target}")
        print(target.name, "verified", len(inputs), "files")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("package", type=Path, nargs="+")
    parser.add_argument("--write", action="store_true", help="Regenerate the specified resource AARs")
    args = parser.parse_args()
    for package in args.package:
        check(package, args.write)
