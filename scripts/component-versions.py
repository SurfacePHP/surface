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


def check_nsh():
    """Native code, platform overlays and Android Java must come from one checkout."""
    backend = tomllib.loads((ROOT / "nsh-backend/Cargo.toml").read_text())
    rev = backend["dependencies"]["nsh-core"]["rev"]
    version = backend["dev-dependencies"]["nsh-engine"]["version"]
    if not re.fullmatch("[0-9a-f]{40}", rev):
        raise ValueError("NSH needs a full commit ID")
    repo = "https://github.com/longbridge/nsh"
    source = f"git+{repo}?rev={rev}#{rev}"
    for folder in (ROOT, ROOT / "nsh-backend"):
        manifest = tomllib.loads((folder / "Cargo.toml").read_text())
        for section in (manifest, *manifest.get("target", {}).values()):
            for group in ("dependencies", "dev-dependencies", "build-dependencies"):
                for alias, dep in section.get(group, {}).items():
                    dep = dep if isinstance(dep, dict) else {"version": dep}
                    name = dep.get("package", alias)
                    if name.startswith("nsh-") and (
                        dep.get("git") != repo or dep.get("rev") != rev or dep.get("version", version) != version
                    ):
                        raise ValueError(f"NSH revision mismatch for {name} in {folder}/Cargo.toml")
        packages = tomllib.loads((folder / "Cargo.lock").read_text())["package"]
        nsh = [p for p in packages if p["name"].startswith("nsh-")]
        if not any(p["name"] == "nsh-core" for p in nsh) or any(
            p.get("source") != source or p["version"] != version for p in nsh
        ):
            raise ValueError(f"Mixed or stale NSH dependencies in {folder}/Cargo.lock")
    for name, pattern in (
        ("scripts/prepare-nsh.php", r"^const REVISION = '([a-f0-9]+)';$"),
        ("platform/android/build-library-tool.sh", r"rev-parse HEAD\)\" == ([a-f0-9]+) "),
        ("platform/android/build-apk.sh", r"^nsh_rev=([a-f0-9]+)$"),
        ("scripts/build-android-sdk.sh", r"^nsh_rev=([a-f0-9]+)$"),
    ):
        if re.findall(pattern, (ROOT / name).read_text(), re.M) != [rev]:
            raise ValueError(f"NSH revision mismatch in {name}")
    print(f"NSH {version} at {rev}")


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
    check_nsh()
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
