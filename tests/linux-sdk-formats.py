#!/usr/bin/env python3
"""Check the payloads and launchers in five local Linux packages without installing them."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import platform
import subprocess
import sys
import tempfile


def check(ok, message):
    if not ok:
        raise RuntimeError(message)


def digest(path):
    with path.open("rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()


def test(kind, source, work, version, sha):
    home = work / "Home"
    home.mkdir()
    env = dict(PATH=os.environ["PATH"], HOME=str(home), TMPDIR=str(work), LANG="C.UTF-8",
               COMPOSER_DISABLE_NETWORK="1", XDG_CACHE_HOME=str(home / ".cache"),
               APPIMAGE_EXTRACT_AND_RUN="1")
    for name in ["LD_LIBRARY_PATH", "RPM_CONFIGDIR"]:
        if name in os.environ:
            env[name] = os.environ[name]

    def run(*cmd, cwd=work, failure=False):
        result = subprocess.run(cmd, cwd=cwd, text=True, env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                                timeout=150, stdin=subprocess.DEVNULL)
        check((result.returncode != 0) == failure, f"{cmd[0]} exited {result.returncode}: {result.stdout[-750:]}")
        return result.stdout.strip()

    directory = work / "Unpacked SDK"
    directory.mkdir()
    prefix = directory / "usr"
    if kind == "deb":
        expected = version.replace("-", "~") + "-1"
        check(run("dpkg-deb", "-f", source, "Version") == expected, "Incorrect DEB version")
        run("dpkg-deb", "-x", source, directory)
    elif kind == "flatpak":
        ref = "app/dev.surfacephp.Studio/x86_64/" + ("beta" if "-" in version else "stable")
        repo = work / "repo"
        run("ostree", "init", "--repo=" + str(repo), "--mode=archive-z2")
        run("flatpak", "build-import-bundle", repo, source)
        run("ostree", "checkout", "-U", "--repo=" + str(repo), ref, work / "export")
        prefix = work / "export/files"
        details = (work / "export/metadata").read_text()
        check("org.gnome.Platform/x86_64/51" in details and "command=surface" in details, "Flatpak metadata")
    elif kind == "AppImage":
        # The AppImage runtime itself creates private (0700) temp directories
        # for --appimage-extract. Check the actual mounted modes in SquashFS.
        offset = run(source, "--appimage-offset")
        check(offset.isdecimal(), "Unexpected AppImage offset")
        run("unsquashfs", "-d", work / "squashfs-root", "-processors", "1", "-offset", offset, source)
        prefix = work / "squashfs-root/usr"
        check((prefix.parent / ".DirIcon").read_bytes().startswith(b"\x89PNG\r\n"), "Expected a PNG")
        check(run(source, "--version") == "SurfacePHP " + version, "AppImage default launcher")
    else:
        run("bsdtar", "-xf", source, "-C", directory)
        if kind == "rpm":
            result = run("rpm", "--dbpath", work / "tmpdb", "-qp", "--queryformat", "%{VERSION}", source)
            check(result == version.replace("-", "~"), "RPM version: " + result)
        elif kind == "pkg.tar.zst":
            expected = version.replace("-beta.", "beta").replace("-rc.", "rc")
            check("pkgver = " + expected + "-1" in (directory / ".PKGINFO").read_text(), "Arch version")
    cli = prefix / "bin/surface"
    payload = prefix / "share/surfacephp"
    check(digest(payload / "surface-sdk-linux-x64.zip") == sha, "Embedded SDK changed")
    check(cli.stat().st_mode & 5 == 5, "Launcher unusable for a regular user")
    check(all(f.stat().st_mode & (5 if f.is_dir() else 4) == (5 if f.is_dir() else 4)
              for f in payload.rglob("*")), "Unreadable packaged files")
    check(run(cli, "--version") == "SurfacePHP " + version, "SDK version")
    check("managed by your Linux package" in run(cli, "upgrade", "--check"), "Missing update guidance")
    run(cli, "update", failure=True)
    expected = json.loads((payload / "catalog/catalog.json").read_bytes())["packages"]
    check(dict(line.split() for line in run(cli, "plugin", "list").splitlines())
          == {name: info["version"] for name, info in expected.items()}, "Catalog mismatch")
    project = work / "Проба SDK"
    run(cli, "new", project)
    run(cli, "plugin", "add", "device", cwd=project)
    (project / "app.php").write_text("""<?php
require getenv('SURFACE_AUTOLOAD');
require __DIR__.'/vendor/autoload.php';
$info = Surface\\Device\\Device::info();
Surface\\App::run(new Surface\\Text('test', 'Result: '.$info['platform']));
""")
    check("Result: linux" in run(cli, "check", project), "Device did not execute")
    data = {"level": "runtime", "mode": "extracted launcher on host", "packages": len(expected),
            "launcher": digest(cli), "sha256": digest(source), "sdkSha256": sha}
    if kind == "AppImage":
        check("Result: linux" in run(source, "check", project), "Portable launcher did not execute Device")
        data["mode"] += " and AppImage extract-and-run"
    return data


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("packages", type=Path)
    parser.add_argument("release", type=Path)
    parser.add_argument("report", type=Path)
    parser.add_argument("--format", choices=["deb", "rpm", "pkg.tar.zst", "AppImage", "flatpak"], action="append")
    args = parser.parse_args()
    if args.report.exists():
        parser.error("Choose a new report file")
    version, sha = (args.release / "install-linux-x64.txt").read_text().split()
    sums = {f.removeprefix("./"): h for h, f in
            (line.split() for line in (args.packages / "SHA256SUMS").read_text().splitlines())}
    results = {}
    os.umask(0o022)
    for kind in args.format or ["deb", "rpm", "pkg.tar.zst", "AppImage", "flatpak"]:
        try:
            source, = args.packages.resolve().glob("*." + kind)
            check(digest(source) == sums[source.name], "Package SHA-256 mismatch")
            with tempfile.TemporaryDirectory(prefix="surface-formats-") as scratch:
                info = test(kind, source, Path(scratch), version, sha)
                results[kind] = {"status": "PASS", **info}
        except Exception as error:
            results[kind] = {"status": "FAIL", "error": str(error)}
        print(kind, results[kind], flush=True)
        args.report.write_text(json.dumps({"host": platform.platform(), "version": version, "command": sys.argv,
                                           "cases": results}, indent=2) + "\n")
    return int(any(v["status"] != "PASS" for v in results.values()))


if __name__ == "__main__":
    sys.exit(main())
