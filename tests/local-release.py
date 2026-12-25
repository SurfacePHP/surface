#!/usr/bin/env python3
"""Test the actual Linux release from a new HOME without a source checkout."""
import argparse
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import tempfile
import zipfile


def digest(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def check(ok, message):
    if not ok:
        raise RuntimeError(message)


def snapshot(directory):
    return {p.relative_to(directory).as_posix(): digest(p) for p in directory.rglob("*") if p.is_file()}


def check_pins(project, version, pins):
    manifest = json.loads((project / "composer.json").read_bytes())
    check(manifest["provide"]["surfacephp/surface"] == version, "Unexpected SDK pin")
    check({k: v for k, v in manifest["require"].items() if "/" in k} == pins, "Different package selection")
    for name in ("composer.lock", "vendor/composer/installed.json"):
        packages = json.loads((project / name).read_bytes())["packages"]
        check(len(packages) == len(pins) and {p["name"]: p["version"] for p in packages} == pins,
              "Unexpected versions in " + name)


def metadata(directory):
    release = json.loads((directory / "release-index.json").read_text())["releases"][0]
    file = release["artifacts"]["linux-x64"]
    check(file["url"] == "surface-sdk-linux-x64.zip", "Expected a local artifact")
    archive = directory / file["url"]
    check(digest(archive) == file["sha256"], "SDK SHA-256 mismatch")
    check((directory / "install-linux-x64.txt").read_text().split() == [release["version"], file["sha256"]],
          "Installer metadata does not match release index")
    with zipfile.ZipFile(archive) as sdk:
        check(sdk.testzip() is None and len(sdk.namelist()) == len(set(sdk.namelist())), "Corrupt archive")
        for name in ("sdk-version", "studio/studio-version"):
            check(sdk.read(name).decode().strip() == release["version"], f"Wrong {name}")
    print(release["version"], file["sha256"], flush=True)
    return release["version"]


def test(work, release, previous):
    home = work / "Home"
    home.mkdir()
    blocked = work / "blocked"
    blocked.mkdir()
    for tool in ["composer", "surface", "php", "curl", "cargo", "git", "npm"]:
        shim = blocked / tool
        shim.write_text('#!/bin/sh\necho "$0" >> "$HOME/unexpected-tools"\nexit 77\n')
        shim.chmod(0o755)
    env = {
        "HOME": str(home), "XDG_CACHE_HOME": str(home / ".cache"), "TMPDIR": str(work),
        "LANG": "C.UTF-8", "COMPOSER_DISABLE_NETWORK": "1", "COMPOSER_HOME": str(home / "composer"),
        "PATH": f"{blocked}:/usr/bin:/bin", "SURFACE_STUDIO_DATA": str(home / "Studio"),
    }
    kit = work / "Поставка %1 # Local"
    kit.mkdir()
    for item in release.iterdir():
        if item.name == "catalog":
            shutil.copytree(item, kit / item.name)
        elif item.is_file() and (item.name.startswith("linux-libsurface_plugin_") or
                                 item.name in {"install.sh", "install-linux-x64.txt", "release-index.json",
                                               "surface-sdk-linux-x64.zip"}):
            shutil.copy2(item, kit / item.name)
    version = metadata(kit)

    def run(*command, cwd=work, expect=None, **overrides):
        args = [str(arg) for arg in command]
        output = subprocess.run(args, text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                                cwd=cwd, env={**env, **overrides}, timeout=180, stdin=subprocess.DEVNULL)
        print(Path(args[0]).name, *args[1:3], "exit", output.returncode, flush=True)
        if expect:
            check(output.returncode != 0 and expect in output.stdout, f"Expected {expect}: {output.stdout[-1200:]}")
        else:
            check(output.returncode == 0, output.stdout[-1200:])
        return output.stdout

    sdk = home / "Установка SDK"
    cli = sdk / "surface"
    env["SURFACE_INSTALL_DIR"] = str(sdk)
    install = ["sh", kit / "install.sh", "--from", kit]
    run(*install)
    run(*install, expect="already exists")
    check(version in run(cli, "--version") and "plugin add" in run(cli, "--help"), "Version/help mismatch")
    check("available: " + version in run(cli, "update", "--check", version), "Local channel mismatch")
    app = work / "Проект # Ω"
    run(cli, "new", app)
    check("Count: 2" in run(cli, "check", app), "Initial events failed")
    check(not (sdk / "plugins").exists() and not (sdk / "packages").exists(), "Unexpected embedded plugins")
    check("surfacephp/device " in run(cli, "plugin", "list"), "Device unavailable")
    catalog = kit / "catalog" / "catalog.json"
    original = catalog.read_bytes()
    catalog.write_bytes(original + b"\n")
    run(cli, "plugin", "add", "device", cwd=app, expect="SHA-256 mismatch")
    catalog.write_bytes(original)
    device = json.loads(original)["packages"]["surfacephp/device"]
    archive = kit / "catalog" / "packages" / f"device-{device['version']}.zip"
    backup = archive.read_bytes()
    archive.write_bytes(backup + b"changed")
    run(cli, "plugin", "add", "device", cwd=app, expect="SHA-256 mismatch")
    check(not (app / "vendor").exists(), "Invalid archive was installed")
    archive.write_bytes(backup)
    run(cli, "plugin", "add", "device", cwd=app)
    (app / "app.php").write_text("""<?php
require getenv('SURFACE_AUTOLOAD');
require __DIR__.'/vendor/autoload.php';
$info = Surface\\Device\\Device::info();
Surface\\App::run(new Surface\\Text('device', 'Device result: '.$info['platform']));
""")
    (app / ".env.local").write_text("EXAMPLE=omit\n")
    library = kit / "linux-libsurface_plugin_device.so"
    backup = library.read_bytes()
    library.write_bytes(backup + b"changed")
    run(cli, "check", app, expect="Checksum mismatch")
    library.write_bytes(backup)
    check("device result: linux" in run(cli, "check", app).lower(),
          "Plugin runtime dispatch failed")
    bundle = work / "Готовый проект"
    run(cli, "build", app, bundle)
    libs = list((bundle / "lib" / "plugins").glob("*"))
    check(len(libs) == 1 and digest(libs[0]) == digest(library), "Wrong library selection")
    check(not (bundle / "app/.env.local").exists() and not (bundle / "app/.surface").exists(), "Local state leaked")
    run(cli, "plugin", "remove", "device", cwd=app)
    check(not (app / "vendor/surfacephp/device").exists(), "Removal failed")
    shutil.rmtree(app)
    sdk.rename(work / "hidden-sdk")
    kit.rename(work / "hidden-release")
    shutil.rmtree(home / ".cache", ignore_errors=True)
    check("device result: linux" in run(bundle / "surface", "--check").lower(), "Standalone needs SDK or source")
    # The remaining checks install at least two more copies of the SDK.
    # Release completed fixtures first, especially on tmpfs.
    shutil.rmtree(bundle)
    shutil.rmtree(work / "hidden-sdk")
    (work / "hidden-release").rename(kit)
    run(*install)
    check(version in run(cli, "--version"), "Reinstallation failed")
    print("Clean install, corruption checks, selection, standalone and reinstall passed", flush=True)

    if previous:
        shutil.rmtree(sdk)
        previous_version = metadata(previous)
        legacy = home / "Обновление SDK"
        env["SURFACE_INSTALL_DIR"] = str(legacy)
        run("sh", kit / "install.sh", "--from", previous)
        cli = legacy / "surface"
        marker = home / "Studio" / "example.db"
        marker.parent.mkdir(exist_ok=True)
        marker.write_bytes(b"retained")
        project = work / "Existing project"
        run(cli, "new", project)
        before = digest(project / "app.php")
        old_catalog = previous / "catalog/catalog.json"
        if old_catalog.is_file():
            old = json.loads(old_catalog.read_bytes())["packages"]
            new = json.loads(original)["packages"]
            selected = ["surfacephp/device", "surfacephp/charts", "surfacephp/clipboard"]
            installed = {name: old[name]["version"] for name in selected}
            expected = {name: new[name]["version"] for name in selected}
            run(cli, "plugin", "add", *selected, cwd=project)
            check_pins(project, previous_version, installed)
            (project / ".surface/user-notes").write_text("preserve")
            saved = snapshot(project)

        def verify(expected):
            check(run(cli, "--version").strip() == f"SurfacePHP {expected}", "SDK version mismatch")
            check((legacy / "studio/studio-version").read_text().strip() == expected, "Studio update mismatch")
            check("Count: 2" in run(cli, "check", project), "Existing application failed")
            check(marker.read_bytes() == b"retained" and digest(project / "app.php") == before, "User data changed")

        verify(previous_version)
        # The previous updater accepts a literal local release index path.
        channel = work / "channel"
        kit.rename(channel)
        env["SURFACE_RELEASE_INDEX"] = str(channel / "release-index.json")
        run(cli, "update", "--check", version)
        archive = channel / "surface-sdk-linux-x64.zip"
        size = archive.stat().st_size
        with archive.open("ab") as stream:
            stream.write(b"corruption")
        run(cli, "update", version, expect="SHA-256 mismatch")
        verify(previous_version)
        with archive.open("r+b") as stream:
            stream.truncate(size)
        run(cli, "upgrade", version)
        env.pop("SURFACE_RELEASE_INDEX")
        verify(version)
        check("surfacephp/device " in run(cli, "plugin", "list"), "Missing catalog after update")
        if old_catalog.is_file():
            check(snapshot(project) == saved, "SDK upgrade edited project dependencies")
            migrated = work / "Updated copy Ω"
            shutil.copytree(project, migrated)
            plan = run(cli, "plugin", "update", "--dry-run", cwd=migrated)
            check("No changes made." in plan and snapshot(migrated) == saved, "Dry run edited the app")
            for name, target in {**expected, "surfacephp/surface": version}.items():
                prior = installed.get(name, previous_version)
                check((f"{name}: {prior} -> {target}" in plan) == (target != prior), "Invalid update plan: " + name)
            package = channel / "catalog/packages" / f"device-{device['version']}.zip"
            data = package.read_bytes()
            package.write_bytes(data + b"corrupt")
            for flags in (["--dry-run"], []):
                run(cli, "plugin", "update", *flags, cwd=migrated, expect="SHA-256 mismatch")
                check(snapshot(migrated) == saved, "Failed update changed the live project")
            package.write_bytes(data)
            run(cli, "plugin", "update", cwd=migrated)
            check_pins(migrated, version, expected)
            check("Count: 2" in run(cli, "check", migrated), "Updated app failed")
            check((migrated / ".surface/user-notes").read_text() == "preserve" and digest(migrated / "app.php") == before,
                  "Lost project files")
            updated = snapshot(migrated)
            check(" -> " not in run(cli, "plugin", "update", "--dry-run", cwd=migrated), "Non-idempotent update")
            check(snapshot(migrated) == updated, "Repeated dry run modified project")
            print("Managed dependencies:", installed, "->", expected, flush=True)
        run(cli, "update", "--rollback")
        verify(previous_version)
        if old_catalog.is_file():
            check(snapshot(project) == saved and snapshot(migrated) == updated, "Rollback overwrote project data")
            check_pins(project, previous_version, installed)
            run(cli, "plugin", "sync", cwd=project)
            check_pins(project, previous_version, installed)
        run(cli, "update", "--rollback")
        verify(version)
        if old_catalog.is_file():
            check_pins(migrated, version, expected)
            check("Count: 2" in run(cli, "check", migrated), "Restored app failed")
        print("Real archive update, failure recovery, rollback and restore passed", flush=True)
    tools = home / "unexpected-tools"
    if tools.exists():
        raise RuntimeError(f"Unexpected global tools: {sorted(set(tools.read_text().splitlines()))}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("release", type=Path)
    parser.add_argument("--previous", type=Path)
    args = parser.parse_args()
    with tempfile.TemporaryDirectory(prefix="surface-release-") as tmp:
        test(Path(tmp), args.release.resolve(), args.previous.resolve() if args.previous else None)
