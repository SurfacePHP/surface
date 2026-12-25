#!/usr/bin/env python3
"""Check that Go installs a current source mirror and rejects stale or unsafe locks."""
import argparse
import copy
import json
import os
from pathlib import Path
import shutil
import subprocess as sp
import sys
import tempfile


ROOT = Path(__file__).resolve().parents[1]
GO = ROOT / "apps/surface-go"


def check_ios_api(project, folder):
    """Exercise the simulator fixture against the real Go mirror with a synthetic transport."""
    script = r"""<?php
        require 'src/Json.php';
        require 'src/Native.php';
        require 'src/NativeRequest.php';
        require getenv('GO_AUTOLOAD');
        function surface_native_call($plugin, $op, $payload) {
            return json_encode(['ok' => true, 'value' => [$plugin, $op, json_decode($payload, true)]]);
        }
        require 'tests/runtime/ios-go/plugins.php';
        if (!Surface\NativeRequest::tick() || Surface\NativeRequest::hasPending()) exit(2);
    """
    env = dict(os.environ, SURFACE_DATA_DIR=str(folder), GO_AUTOLOAD=str(project / "vendor/autoload.php"))
    sp.run(["php"], cwd=ROOT, input=script, env=env, text=True, timeout=20, check=True)
    rows = [json.loads(line) for line in (folder / "plugins.jsonl").read_text().splitlines()]
    sys.path.insert(0, str(ROOT / "scripts"))
    from rc_ios import OPERATIONS, CLASSES
    payloads = {"permissions": {"permission": "camera"}, "force_update": {"minimum": 1}}
    if len(rows) != len(OPERATIONS) or {item[0] for item in rows} != OPERATIONS.keys():
        raise RuntimeError("Missing or duplicate PHP plugin calls")
    for name, cls, method, args in rows:
        if (cls != CLASSES[name] or method != OPERATIONS[name]
                or args != [name, method, payloads.get(name, [])]):
            raise RuntimeError("Different PHP plugin call: " + name)
    print("PASS twelve public plugin methods with simulated native transport", flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--composer-phar", type=Path)
    args = parser.parse_args()
    with tempfile.TemporaryDirectory(prefix="surface-go-test-") as tmp:
        folder = Path(tmp)
        source = folder / "Go Ω"
        source.mkdir()
        for name in ("prepare.py", "composer.json", "composer.lock", "Servers.php", "app.php"):
            shutil.copyfile(GO / name, source / name)
        shutil.copytree(GO / "branding", source / "branding")
        destination = folder / "prepared app"
        lock = source / "composer.lock"
        original = json.loads(lock.read_bytes())
        env = dict(os.environ, SURFACE_SOURCE_ROOT=str(ROOT), COMPOSER_DISABLE_NETWORK="1", HOME=tmp,
                   COMPOSER_VENDOR_DIR=str(folder / "outside"))
        cmd = [sys.executable, "-B", source / "prepare.py", destination]
        if args.composer_phar:
            cmd.extend(["--composer-phar", args.composer_phar.resolve(strict=True)])

        def invoke(label, message=None):
            result = sp.run(cmd, cwd=folder, env=env, stdin=sp.DEVNULL, capture_output=True, text=True, timeout=60)
            log = result.stdout + result.stderr
            if message is None:
                ok = result.returncode == 0 and "Prepared 33 local packages" in log
            else:
                ok = result.returncode != 0 and message in log
            if not ok or (folder / "outside").exists() or list(folder.glob(".go-*")):
                raise RuntimeError(f"{label}: exit {result.returncode}: {log[-500:]}")
            print("PASS", label, flush=True)

        destination.mkdir()
        marker = destination / "keep"
        marker.write_bytes(b"original")
        invoke("occupied directory", "Choose a new build directory")
        if marker.read_bytes() != b"original":
            raise RuntimeError("Changed original target")
        marker.unlink()
        destination.rmdir()
        destination.symlink_to(folder / "absent")
        invoke("dangling link", "Choose a new build directory")
        destination.unlink()

        def stale_metadata(p):
            p["extra"]["surfacephp"]["android"]["class"] = "org.example.OldClass"

        for label, edit, error in (
            ("wrong version", lambda p: p.update(version="99.0.0"), "pins differ"),
            ("non-local path", lambda p: p["dist"].update(url="../missing"), "Expected a local package"),
            ("stale registration", stale_metadata, "Stale Go metadata"),
            ("symlink override", lambda p: p["transport-options"].update(symlink=True), "Expected a local package"),
        ):
            fixture = copy.deepcopy(original)
            edit(fixture["packages"][0])
            lock.write_text(json.dumps(fixture))
            invoke(label, error)
            if destination.exists() or destination.is_symlink():
                raise RuntimeError("Invalid lock published a project")
        shutil.copyfile(GO / "composer.lock", lock)
        invoke("offline mirror")
        mirrors = destination / "vendor/surfacephp"
        if len(list(mirrors.iterdir())) != 33 or (mirrors / "admob").exists():
            raise RuntimeError("Unexpected Go package selection")
        check_ios_api(destination, folder)
        for path in destination.rglob("*"):
            if path.is_symlink() or path.name in (".git", "target", ".surface"):
                raise RuntimeError("Build cache or link copied")


if __name__ == "__main__":
    main()
