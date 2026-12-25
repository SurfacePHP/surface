#!/usr/bin/env python3
"""Build local Composer artifact repositories. Each entry comes from one package tree."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import tempfile
import zipfile


ROOT = Path(__file__).resolve().parents[1]
VERSION = re.compile(r"\d+\.\d+\.\d+(?:-(?:beta|rc)\.[1-9][0-9]*)?")
SOURCES = {"android", "bin", "branding", "docs", "ios", "macos", "native", "res", "src", "tests"}
TOP = {"LICENSE", "README.md", "CHANGELOG.md", "Cargo.lock", "Cargo.toml", "AndroidManifest.xml", "composer.json"}
SKIP = {".git", ".surface", "target", "vendor", "node_modules", "__pycache__", ".phpunit.cache"}
SECRET = re.compile(r"(^\.env|^auth\.json$|^google-services\.json$|^googleservice-info\.plist$|"
                    r"^id_(rsa|ed25519)$|\.(jks|key|p8|pem|pfx|p12|keystore|mobileprovision)$)", re.I)


def digest(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def encode(data):
    return (json.dumps(data, indent=4, ensure_ascii=False) + "\n").encode()


def source_files(source, manifest):
    allowed = TOP.copy()
    for file in manifest.get("extra", {}).get("surfacephp", {}).get("android", {}).get("libraries", []):
        if re.fullmatch(r"[\w.-]+\.(?:aar|jar|dex)", file) and not file.endswith("-config.aar"):
            allowed.add(file)
    for base, dirs, files in os.walk(source):
        base = Path(base)
        dirs[:] = sorted(d for d in dirs if d not in SKIP and (base != source or d in SOURCES))
        for name in dirs + files:
            if base == source and name not in allowed | SOURCES:
                continue
            path = base / name
            if path.is_symlink() or SECRET.search(name) or "\\" in name or ":" in name:
                raise ValueError(f"Unexpected package entry: {path}")
            if name in files:
                if not path.is_file():
                    raise ValueError(f"Not a regular file: {path}")
                yield path


def package(out, slug, source, version, cache):
    if not re.fullmatch(r"[a-z][a-z0-9-]+", slug) or not VERSION.fullmatch(version) or source.is_symlink():
        raise ValueError(f"Invalid package source: {source}")
    manifest = json.loads((source / "composer.json").read_text())
    name = manifest["name"]
    if name != "surfacephp/" + slug or "version" in manifest or manifest["type"] != "library":
        raise ValueError(f"Unexpected manifest: {name}")
    # Composer's artifact driver needs a version inside the ZIP. The VCS
    # composer.json stays tag-driven and is never rewritten by this packager.
    manifest["version"] = version
    archive = out / "packages" / f"{slug}-{version}.zip"
    with zipfile.ZipFile(archive, "x") as z:
        for path in sorted(source_files(source, manifest)):
            relative = path.relative_to(source).as_posix()
            info = zipfile.ZipInfo(relative, date_time=(2000, 1, 1, 0, 0, 0))
            info.create_system = 3
            info.external_attr = (stat.S_IFREG | (0o755 if path.stat().st_mode & 0o111 else 0o644)) << 16
            data = encode(manifest) if relative == "composer.json" else path.read_bytes()
            z.writestr(info, data, compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)
        if not {"composer.json", "LICENSE", "README.md"} <= set(z.namelist()):
            raise ValueError(f"Missing documentation or license: {name}")
    libraries = {}
    plugin = manifest.get("extra", {}).get("surfacephp", {}).get("plugin")
    if cache and plugin:
        if plugin != slug.replace("-", "_"):
            raise ValueError(f"Mismatched plugin identifier: {name}")
        for platform, prefix, extension in (
            ("linux", "lib", "so"), ("windows/x64", "", "dll"), ("macos/arm64", "lib", "dylib"),
            ("macos/x86_64", "lib", "dylib"), ("android/x86_64", "lib", "so"), ("android/arm64-v8a", "lib", "so")
        ):
            key = f"{platform}/{prefix}surface_plugin_{plugin}.{extension}"
            path = cache / key
            if path.is_file():
                if path.is_symlink() or not path.resolve().is_relative_to(cache.resolve()):
                    raise ValueError(f"Invalid native library: {key}")
                dest = out / "native" / key
                dest.parent.mkdir(exist_ok=True, parents=True)
                shutil.copyfile(path, dest)
                libraries[key] = digest(dest)
    return name, {"version": version, "sha256": digest(archive), "native": libraries}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path)
    inputs = parser.add_mutually_exclusive_group()
    inputs.add_argument("--additional", type=Path, help="Separate catalog from an explicit directory-to-version map")
    inputs.add_argument("--dev-client", type=Path, help="Include the standalone launcher in the public catalog")
    parser.add_argument("--cache", type=Path, help="Platform libraries for an additional catalog")
    args = parser.parse_args()
    if args.cache and not args.additional:
        parser.error("Use the SDK's plugin-assets.json for public native libraries")
    if args.output.exists() or args.output.is_symlink():
        parser.error("Choose a fresh catalog directory")
    versions = json.loads((ROOT / "scripts/component-versions.json").read_text())
    if args.additional:
        paths = [(Path(d).name, Path(d), v) for d, v in json.loads(args.additional.read_text()).items()]
        if any(slug in versions["plugins"] or slug == "dev-client" for slug, _, _ in paths):
            parser.error("Additional catalogs must not shadow public packages")
    else:
        paths = [(slug, ROOT / "plugins" / slug, v) for slug, v in versions["plugins"].items()]
        submodules = set(re.findall(r"(?m)^\s*path = plugins/([a-z0-9-]+)$", (ROOT / ".gitmodules").read_text()))
        if set(versions["plugins"]) != submodules:
            raise ValueError("Public versions must match the pinned plugin list")
        if args.dev_client:
            paths.append(("dev-client", args.dev_client, versions["dev-client"]))
    args.output.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(dir=args.output.parent) as work:
        out = Path(work) / "catalog"
        (out / "packages").mkdir(parents=True)
        items = dict(package(out, *entry, args.cache) for entry in sorted(paths))
        if not items or len(items) != len(paths):
            raise ValueError("Empty or duplicate package list")
        (out / "catalog.json").write_bytes(encode({"schema": 1, "sdk": versions["sdk"], "packages": items}))
        print(len(items), "packages;", digest(out / "catalog.json"), args.output)
        out.rename(args.output)


if __name__ == "__main__":
    main()
