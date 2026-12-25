#!/usr/bin/env python3
"""Install the locked Surface Go packages from a source-only local checkout."""
import argparse
import json
import os
from pathlib import Path
import runpy
import shutil
import subprocess
import tempfile


GO = Path(__file__).resolve().parent


def read(path):
    return json.loads(path.read_bytes())


def copy(source, target):
    if not source.is_file() or source.is_symlink():
        raise ValueError(f"Expected a regular source file: {source}")
    target.parent.mkdir(parents=True, exist_ok=True)
    shutil.copy2(source, target)


def verify_packages(path, pins, root):
    data = read(path)
    entries = data["packages"]
    if data.get("packages-dev"):
        raise ValueError("Unexpected development packages in the Go lock")
    if len(entries) != len(pins) or {p["name"]: p["version"] for p in entries} != pins:
        raise ValueError(f"Surface Go pins differ from {path.name}")
    for package in entries:
        dist = package["dist"]
        slug = package["name"].split("/")[1]
        if (dist["type"] != "path" or dist["url"] != "../../plugins/" + slug
                or package.get("source") or package.get("transport-options", {}).get("symlink") is not False):
            raise ValueError(f"Expected a local package: {package['name']}")
        # Composer uses the lock's autoload and native registration metadata
        # even when the mirrored sources have changed since the last update.
        folder = root / "plugins" / slug
        if folder.is_symlink() or (folder / "composer.json").is_symlink():
            raise ValueError(f"Invalid plugin checkout: {slug}")
        source = read(folder / "composer.json")
        for key in ("name", "type", "autoload", "require", "extra", "conflict", "replace", "provide"):
            if package.get(key) != source.get(key):
                raise ValueError(f"Stale Go metadata: {package['name']} {key} in {path.name}")


def prepare(root, output, composer):
    versions = read(root / "scripts/component-versions.json")
    manifest = read(GO / "composer.json")
    pins = {"surfacephp/" + slug: pin for slug, pin in versions["plugins"].items() if slug != "admob"}
    if (len(pins) != 33 or manifest["provide"]["surfacephp/surface"] != versions["sdk"]
            or manifest["require"] != {"php": "^8.4.1", **pins}
            or manifest["repositories"] != [{"type": "path", "url": "../../plugins/*",
                                             "options": {"symlink": False, "reference": "config", "versions": pins}},
                                            {"packagist.org": False}]):
        raise ValueError("Check SDK version, path repository and stock Go packages")
    verify_packages(GO / "composer.lock", pins, root)
    sources = runpy.run_path(str(root / "scripts/package-catalog.py"))["source_files"]
    output.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(dir=output.parent, prefix=".go-") as tmp:
        work = Path(tmp)
        project = work / "apps/surface-go"
        for name in ("app.php", "Servers.php", "composer.json", "composer.lock"):
            copy(GO / name, project / name)
        for platform in ("android", "ios"):
            for file in sorted((GO / "branding" / platform).rglob("*")):
                if file.is_symlink() or file.is_file():
                    if file.suffix not in (".png", ".xml"):
                        raise ValueError(f"Unexpected icon resource: {file}")
                    copy(file, project / file.relative_to(GO))
        # Composer mirrors entire path repositories, including ignored Cargo
        # caches. Give it the same file set as the distribution packager.
        for name in pins:
            folder = root / "plugins" / name.split("/")[1]
            package = read(folder / "composer.json")
            if folder.is_symlink() or package["name"] != name or "version" in package:
                raise ValueError(f"Invalid plugin checkout: {name}")
            for source in sources(folder, package):
                copy(source, work / source.relative_to(root))
        env = dict(os.environ, COMPOSER_HOME=str(work / "composer"), COMPOSER_DISABLE_NETWORK="1",
                   COMPOSER_ROOT_VERSION=versions["go"])
        for key in ("COMPOSER", "COMPOSER_VENDOR_DIR", "COMPOSER_BIN_DIR"):
            env.pop(key, None)
        subprocess.run([*composer, "install", "--no-scripts", "--no-plugins", "--no-interaction",
                        "--no-progress", "--no-cache", "--no-dev"], check=True, cwd=project, env=env)
        verify_packages(project / "vendor/composer/installed.json", pins, work)
        for name in pins:
            mirror = project / "vendor" / name
            if mirror.is_symlink() or not (mirror / "composer.json").is_file():
                raise ValueError(f"Missing package mirror: {name}")
        if output.exists() or output.is_symlink():
            raise FileExistsError(output)
        project.rename(output)
    print(f"Prepared {len(pins)} local packages for Surface Go {versions['go']}")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path, help="A new directory for the build project")
    parser.add_argument("--composer-phar", type=Path, help="Use this local PHAR with PHP")
    args = parser.parse_args()
    if args.output.exists() or args.output.is_symlink():
        parser.error("Choose a new build directory")
    root = Path(os.environ.get("SURFACE_SOURCE_ROOT", GO.parents[1])).resolve()
    composer = ["php", args.composer_phar.resolve()] if args.composer_phar else ["composer"]
    prepare(root, args.output.absolute(), composer)


if __name__ == "__main__":
    main()
