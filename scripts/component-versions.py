#!/usr/bin/env python3
"""Check first-party versions; --write refreshes Cargo coordinates and Go's path repository."""
import argparse
import json
from pathlib import Path
import re
import tomllib


ROOT = Path(__file__).resolve().parents[1]
VERSION = re.compile(r"(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-(?:beta|rc)\.[1-9][0-9]*)?")
changes = {}


def cargo(path, version, inherited=None):
    manifest = tomllib.loads(path.read_text())["package"]
    name = manifest["name"]
    if not (name == "surface" or name.startswith(("surface-", "surface_"))):
        raise ValueError(f"Unexpected crate {name} in {path}")
    old = re.escape(manifest["version"])
    for target in [path, path.with_suffix(".lock"), *(inherited or [])]:
        text = changes.get(target, target.read_text())
        prefix = r'(^name\s*=\s*"' + re.escape(name) + r'"\nversion\s*=\s*")'
        updated, count = re.subn(prefix + old + '"', rf'\g<1>{version}"', text, flags=re.M)
        if count != 1:
            raise ValueError(f"Unmatched {name} in {target}; check lock files first")
        if updated != text:
            changes[target] = updated


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--write", action="store_true")
    parser.add_argument("--additional", type=Path, help="JSON map of extra package directories to versions")
    args = parser.parse_args()
    versions = json.loads(Path(__file__).with_suffix(".json").read_text())
    plugins = versions.pop("plugins")
    packages = {ROOT / "plugins" / k: v for k, v in plugins.items()}
    if args.additional:
        packages.update({Path(k): v for k, v in json.loads(args.additional.read_text()).items()})
    if not all(VERSION.fullmatch(v) for v in [*versions.values(), *packages.values()]):
        raise ValueError("Invalid component version")
    cargo(ROOT / "Cargo.toml", versions["sdk"])
    cargo(ROOT / "nsh-backend/Cargo.toml", versions["sdk"], [ROOT / "Cargo.lock"])
    cargo(ROOT / "platform/android/libraries/Cargo.toml", versions["sdk"])
    for folder, version in packages.items():
        manifest = json.loads((folder / "composer.json").read_text())
        if manifest["name"] != "surfacephp/" + folder.name or "version" in manifest:
            raise ValueError(f"Invalid VCS package: {folder}")
        for path in [folder / "Cargo.toml", *folder.glob("native/*/Cargo.toml")]:
            if path.is_file():
                cargo(path, version)
    go = ROOT / "apps/surface-go/composer.json"
    manifest = json.loads(go.read_text())
    required = manifest["require"]
    catalog = manifest["repositories"][0]["options"]["versions"]
    if set(catalog) != set(required) - {"php"} or set(catalog) != {
        "surfacephp/" + k for k in plugins if k != "admob"
    }:
        raise ValueError("Surface Go plugin set differs from the stock catalog")
    manifest["provide"]["surfacephp/surface"] = versions["sdk"]
    required["php"] = "^8.4.1"
    for name in catalog:
        catalog[name] = required[name] = plugins[name.split("/")[1]]
    text = json.dumps(manifest, indent=4) + "\n"
    if text != go.read_text():
        changes[go] = text
    for path, content in changes.items():
        print(path)
        if args.write:
            path.write_text(content)
    if changes and not args.write:
        raise SystemExit("Stale first-party versions. Run with --write and refresh Go's composer.lock.")
    print(f"{len(packages)} plugins; {len(changes)} updated files; SDK {versions['sdk']}")


if __name__ == "__main__":
    main()
