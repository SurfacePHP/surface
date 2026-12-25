#!/usr/bin/env python3
"""Create and maintain SurfacePHP packages from a single checkout."""
import argparse
from html import escape
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys


HERE = Path(__file__).resolve().parent
SLUG = re.compile(r"[a-z][a-z0-9]*(?:-[a-z][a-z0-9]*)*")
FEATURE = re.compile(r"[a-z][a-z0-9]*(?:-[a-z0-9]+)*")
REQUIREMENTS = {"php": "^8.4", "surfacephp/surface": ">=0.1.0 <2.0"}
IGNORE = ("/vendor/", "/target/", "/.phpunit.cache/")


def names(slug):
    if not SLUG.fullmatch(slug) or len(slug) > 64:
        raise ValueError(f"Invalid package name: {slug}")
    return slug.replace("-", "_"), "".join(word.capitalize() for word in slug.split("-"))


def vendor_namespace(vendor):
    return "Surface" if vendor == "surfacephp" else names(vendor)[1]


def write_readme(dest, title, description, cls, setup, intro, example, vendor):
    (dest / "docs").mkdir(exist_ok=True)
    banner = (HERE / "templates/banner.svg.tpl").read_text()
    size = min(90, 1260 // len(title))
    (dest / "docs/banner.svg").write_text(
        banner.replace("@TITLE@", escape(title)).replace("@SIZE@", str(size))
    )
    text = (HERE / "templates/README.md.tpl").read_text()
    fields = dict(TITLE=escape(title), DESCRIPTION=escape(description), CLASS=cls,
                   SLUG=dest.name, SETUP=setup, INTRO=intro, EXAMPLE=example,
                   VENDOR=vendor, NAMESPACE=vendor_namespace(vendor))
    (dest / "README.md").write_text(re.sub(r"@([A-Z]+)@", lambda m: fields[m[1]], text))


def create(args):
    slug = args.name
    plugin, cls = names(slug)
    vendor = args.vendor
    namespace = f"{vendor_namespace(vendor)}\\{cls}"
    java_vendor = vendor.replace("-", "_")
    subprocess.run(["php", "-l"], input=f"<?php namespace {namespace}; final class {cls} {{}}",
                   text=True, stdout=subprocess.DEVNULL, check=True)
    if args.feature:
        if not FEATURE.fullmatch(args.feature):
            raise ValueError("Expected a Cargo feature name")
        metadata = {"features": [args.feature]}
        kind = "feature"
    else:
        metadata = {"plugin": plugin, "desktopPlatforms": [], "android": {
            "class": f"dev.{java_vendor}.plugins.{plugin}.{cls}",
            "sources": "android", "permissions": [],
        }}
        kind = "android"
    manifest = {
        "name": vendor + "/" + slug,
        "description": args.description or f"{cls} for SurfacePHP",
        "type": "library",
        "license": "MIT",
        "require": REQUIREMENTS,
        "autoload": {"psr-4": {namespace + "\\": "src/"}},
        "extra": {"surfacephp": metadata},
    }
    dest = args.directory / slug
    dest.mkdir(parents=True, exist_ok=False)
    (dest / "src").mkdir()
    (dest / "composer.json").write_text(json.dumps(manifest, indent=4) + "\n")
    (dest / ".gitignore").write_text("\n".join(IGNORE) + "\n")
    shutil.copyfile(HERE / "LICENSE", dest / "LICENSE")
    write_readme(
        dest, slug.replace("-", " ").title(), manifest["description"], cls,
        f"Rebuild your app with the `{args.feature}` feature." if args.feature else "Rebuild your Android app.",
        "In your component tree:" if args.feature else "From a button handler:",
        f"$view = {cls}::view('example');" if args.feature else f"$request = {cls}::ping();",
        vendor,
    )
    files = {kind + ".php.tpl": dest / "src" / (cls + ".php")}
    if args.android:
        (dest / "android").mkdir()
        files["android.java.tpl"] = dest / "android" / (cls + ".java")
    for template, path in files.items():
        text = (HERE / "templates" / template).read_text()
        path.write_text(text.replace("@CLASS@", cls).replace("@PLUGIN@", plugin)
                        .replace("@NAMESPACE@", vendor_namespace(vendor)).replace("@JAVA_VENDOR@", java_vendor))
    print(dest)


def adoption_changes(path, manifest):
    """Only fill missing defaults. Preserve bounded requirements and custom rules."""
    ignore = path / ".gitignore"
    if ignore.is_symlink():
        raise ValueError(f"Refusing symlink: {ignore}")
    current = ignore.read_text() if ignore.exists() else ""
    missing = [rule for rule in IGNORE if rule not in current.splitlines()]
    if missing:
        prefix = current + ("\n" if current and not current.endswith("\n") else "")
        yield ignore, prefix + "\n".join(missing) + "\n"
    requirements = manifest["require"]
    updated = {key: value for key, value in REQUIREMENTS.items() if requirements.get(key) in (None, "*")}
    if updated:
        normalized = {**manifest, "require": {**requirements, **updated}}
        yield path / "composer.json", json.dumps(normalized, indent=4, ensure_ascii=False) + "\n"


def check(path, manifest, vendor):
    plugin, cls = names(path.name)
    namespace = vendor_namespace(vendor)
    for prefix in manifest["autoload"]["psr-4"]:
        if prefix.lower() == f"{namespace}\\{cls}\\".lower():
            cls = prefix.split("\\")[1]
            break
    if manifest["name"] != vendor + "/" + path.name or manifest["license"] != "MIT":
        raise ValueError("Unexpected package name or license")
    if not (path / "LICENSE").is_file() or not (path / "README.md").is_file():
        raise ValueError("Missing LICENSE or README.md")
    if manifest["autoload"]["psr-4"].get(f"{namespace}\\{cls}\\") != "src/":
        raise ValueError("Unexpected PSR-4 namespace")
    if not (path / "src" / (cls + ".php")).is_file():
        raise ValueError(f"Missing src/{cls}.php")
    if manifest.get("type") != "library" or not isinstance(manifest.get("require"), dict):
        raise ValueError("Expected a Composer library with a require object")
    metadata = manifest["extra"]["surfacephp"]
    features = metadata.get("features", [])
    if not isinstance(features, list) or any(not isinstance(f, str) or not FEATURE.fullmatch(f) for f in features):
        raise ValueError("Invalid runtime features")
    if "phpOnly" in metadata:
        if len(metadata) != 1 or metadata["phpOnly"] is not True:
            raise ValueError("PHP-only packages cannot declare native bindings")
    elif "plugin" in metadata:
        if metadata["plugin"] != plugin:
            raise ValueError("Native plugin ID does not match package")
    elif not features or "android" in metadata:
        raise ValueError("Expected a native plugin ID or runtime features")
    if "android" in metadata:
        android = metadata["android"]
        folder = (path / android["sources"]).resolve()
        if not folder.is_relative_to(path.resolve()) or not list(folder.rglob(android["class"].split(".")[-1] + ".java")):
            raise ValueError("Missing Android entry class")
    subprocess.run(["composer", "validate", "--no-check-publish", "--no-interaction", "--no-plugins", "--quiet"],
                   cwd=path, check=True, stdout=subprocess.DEVNULL)
    for source in (path / "src").rglob("*.php"):
        subprocess.run(["php", "-l", str(source)], check=True, stdout=subprocess.DEVNULL)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    new = commands.add_parser("new")
    new.add_argument("name")
    new.add_argument("--directory", type=Path, default=Path("plugins"))
    new.add_argument("--description")
    mode = new.add_mutually_exclusive_group(required=True)
    mode.add_argument("--android", action="store_true")
    mode.add_argument("--feature")
    commands.add_parser("check").add_argument("packages", nargs="*", type=Path)
    adopt = commands.add_parser("adopt", help="Apply shared defaults without replacing implementations")
    adopt.add_argument("packages", nargs="+", type=Path)
    adopt.add_argument("--write", action="store_true")
    sync = commands.add_parser("sync")
    sync.add_argument("packages", nargs="+", type=Path)
    sync.add_argument("--sdk", required=True, help="Composer version constraint")
    sync.add_argument("--write", action="store_true")
    for command in commands.choices.values():
        command.add_argument("--vendor", default="surfacephp", help="Composer vendor (default: surfacephp)")
    args = parser.parse_args()
    if args.command == "new":
        create(args)
        return
    if not args.packages:
        args.packages = sorted(path for path in Path("plugins").iterdir() if path.is_dir())
        if not args.packages:
            raise ValueError("No plugins found")
    changes = {}
    for path in args.packages:
        file = path / "composer.json"
        if path.is_symlink() or file.is_symlink():
            raise ValueError(f"Refusing symlink: {path}")
        manifest = json.loads(file.read_text())
        try:
            check(path, manifest, args.vendor)
            pending = dict(adoption_changes(path, manifest))
            if args.command == "adopt":
                changes.update(pending)
            elif pending:
                raise ValueError("Missing skeleton defaults; run adopt first")
        except (KeyError, ValueError, TypeError, AttributeError, subprocess.CalledProcessError) as error:
            raise ValueError(f"{path}: {error}") from error
        if args.command == "sync":
            old = manifest["require"]["surfacephp/surface"]
            if old == args.sdk:
                continue
            print(f"{path}: {old} -> {args.sdk}")
            if args.write:
                subprocess.run(["composer", "require", "--no-update", "--no-plugins", "--no-scripts",
                                "--no-interaction", "surfacephp/surface:" + args.sdk], cwd=path, check=True)
    if args.command == "adopt":
        for file, content in changes.items():
            print(file)
            if args.write:
                file.write_text(content)
        print(f"{len(changes)} files {'updated' if args.write else 'would change'}")
    elif args.command == "check":
        print(f"{len(args.packages)} packages passed")


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, subprocess.CalledProcessError) as error:
        sys.exit(f"plugin: {error}")
