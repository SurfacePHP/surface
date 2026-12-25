#!/usr/bin/env python3
"""Replay a whole installed Composer catalog upgrade in an empty Linux home."""
import argparse
from collections import Counter
import hashlib
import json
import os
from pathlib import Path
import runpy
import shutil
import subprocess as sp
import tempfile
import zipfile


helpers = runpy.run_path(str(Path(__file__).with_name("local-release.py")))
check, digest, snapshot, check_pins = (helpers[name] for name in ("check", "digest", "snapshot", "check_pins"))


def load(path):
    return json.loads(path.read_bytes())


def context(cli, release, extra, home):
    version = (cli.parent / "sdk-version").read_text().strip()
    env = dict(HOME=str(home), TMPDIR=str(home), COMPOSER_DISABLE_NETWORK="1", LANG="C.UTF-8",
               SURFACE_LOCAL_RELEASE=str(release), PATH="/usr/bin:/bin")
    if extra:
        env.update(SURFACE_PLUGIN_CATALOG=str(extra), SURFACE_PLUGIN_CATALOG_SHA256=digest(extra / "catalog.json"))
    indexes = [release / "catalog", *([extra] if extra else [])]
    packages = {}
    for folder in indexes:
        path = folder / "catalog.json"
        manifest = load(path)
        check(manifest["sdk"] == version and manifest["schema"] == 1, "Mismatched catalog")
        check(not packages.keys() & manifest["packages"].keys(), "Overlapping catalogs")
        packages.update(manifest["packages"])
        print(version, len(manifest["packages"]), "catalog", digest(path), flush=True)
    packages.pop("surfacephp/dev-client")

    def run(*command, project=None, fail=None, **override):
        output = sp.run([cli, *command], cwd=project or home, env={**env, **override}, timeout=180,
                        capture_output=True, text=True, stdin=sp.DEVNULL)
        text = output.stdout + output.stderr
        if fail:
            check(output.returncode != 0 and fail in text, f"Expected {fail}: {text[-750:]}")
        else:
            check(output.returncode == 0, text[-750:])
        return text

    return version, packages, run


def verify(project, version, entries):
    pins = {name: entry["version"] for name, entry in entries.items()}
    check_pins(project, version, pins)
    files = 0
    expected = {}
    for name, entry in entries.items():
        archive = "packages/" + name.split("/")[1] + "-" + entry["version"] + ".zip"
        expected[archive] = entry["sha256"]
        expected.update({"native/" + key: sha for key, sha in entry["native"].items()})
        package = project / "vendor" / name
        path = project / ".surface/local" / archive
        check(digest(path) == entry["sha256"], f"Changed source archive: {name}")
        with zipfile.ZipFile(path) as z:
            contents = z.namelist()
            check(len(set(contents)) == len(contents) and snapshot(package) == {
                rel: hashlib.sha256(z.read(rel)).hexdigest() for rel in contents
            }, "Incorrectly installed package: " + name)
            files += len(contents)
    actual = snapshot(project / ".surface/local")
    actual.pop("state.json")
    check(actual == expected, "Missing or stale package files or native libraries")
    print(version, len(entries), "packages,", files, "matching files,", len(expected) - len(entries),
          "native assets,", dict(Counter(pins.values())), flush=True)


def test(args, home):
    old_version, old, previous = context(args.previous, args.old_kit, args.old_extra, home)
    version, new, current = context(args.sdk, args.kit, args.extra, home)
    check(len(old) == (50 if args.extra else 34) and old.keys() == new.keys(), "Different plugin sets")
    project = home / "Upgrade Ω"
    previous("new", project)
    previous("plugin", "add", *sorted(old), project=project)
    verify(project, old_version, old)
    notes = project / ".surface/keep.txt"
    notes.write_text("User notes Ω")
    saved = snapshot(project)
    plan = current("plugin", "update", "--dry-run", project=project)
    changes = {name: (old[name]["version"], entry["version"]) for name, entry in new.items()}
    changes["surfacephp/surface"] = (old_version, version)
    lines = sorted(f"{key}: {a} -> {b}" for key, (a, b) in changes.items() if a != b)
    check(lines and sorted(line for line in plan.splitlines() if " -> " in line) == lines, "Wrong update plan")
    check("No changes made." in plan and snapshot(project) == saved, "Dry run changed files")
    if args.extra:
        bad = home / "Incomplete catalog"
        shutil.copytree(args.extra, bad)
        artifacts = [next((bad / "packages").glob("*.zip"))]
        native = sorted(path for entry in new.values() for path in entry["native"])
        if native:
            artifacts.append(bad / "native" / native[0])
        for artifact in artifacts:
            with artifact.open("ab") as handle:
                handle.write(b"truncated-download-test")
            for flags in (["--dry-run"], []):
                current("plugin", "update", *flags, project=project, SURFACE_PLUGIN_CATALOG=str(bad),
                        fail="SHA-256 mismatch: " + artifact.name)
                check(snapshot(project) == saved, "Failed update modified files")
            shutil.copyfile(args.extra / artifact.relative_to(bad), artifact)
            print("Rejected damaged", artifact.name, "twice; project unchanged", flush=True)
    current("plugin", "update", project=project)
    verify(project, version, new)
    for name in ("app.php", ".gitignore", ".surface/keep.txt"):
        check(digest(project / name) == saved[name], "Unrelated file changed: " + name)
    after = snapshot(project)
    check(" -> " not in current("plugin", "update", "--dry-run", project=project), "Repeated plan includes changes")
    check(snapshot(project) == after, "Second dry run changed files")
    moved = home / "Relocated project"
    moved.mkdir()
    for name in ("composer.json", "composer.lock", "app.php"):
        shutil.copyfile(project / name, moved / name)
    current("plugin", "sync", project=moved)
    verify(moved, version, new)
    print("PASS:", len(lines) - int(old_version != version), "package upgrades,",
          len(new) - len(lines) + int(old_version != version), "unchanged, dry run and offline restore", flush=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("previous", "old_kit", "sdk", "kit"):
        parser.add_argument(name, type=lambda path: Path(path).resolve(strict=True))
    parser.add_argument("--old-extra", type=lambda path: Path(path).resolve(strict=True))
    parser.add_argument("--extra", type=lambda path: Path(path).resolve(strict=True))
    options = parser.parse_args()
    if bool(options.old_extra) != bool(options.extra):
        parser.error("Supply both --old-extra and --extra, each pointing at a catalog directory")
    os.umask(0o077)
    with tempfile.TemporaryDirectory(prefix="surface-catalog-upgrade-") as tmp:
        test(options, Path(tmp))
