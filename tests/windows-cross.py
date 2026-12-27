#!/usr/bin/env python3
"""Cross-build the Windows host with verified PHP archives and an existing isolated xwin sysroot."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess as sp
import zipfile

ROOT = Path(__file__).resolve().parents[1]
TARGET = "x86_64-pc-windows-msvc"
WINDOWS = ROOT / "platform/windows"


def run(cmd, env, **kwargs):
    return sp.run(cmd, check=True, cwd=ROOT, env=env, **kwargs)


def verify(base, version):
    script = (WINDOWS / "build-runtime.ps1").read_text()
    archives = re.findall(r'''Expand-VerifiedArchive "([^"]+)" `\s*'([a-f0-9]{64})' "\$work/([a-z]+)"''', script)
    if len(archives) != 2:
        raise ValueError("Expected PHP runtime and development archives")
    for name, expected, folder in archives:
        archive = base / name.replace("$version", version)
        if hashlib.sha256(archive.read_bytes()).hexdigest() != expected:
            raise ValueError(f"Wrong checksum for {archive}")
        with zipfile.ZipFile(archive) as zip_file:
            for file in zip_file.infolist():
                if file.is_dir():
                    continue
                path = base / folder / file.filename
                if not path.resolve().is_relative_to(base / folder) or path.read_bytes() != zip_file.read(file):
                    raise ValueError(f"Runtime differs from archive: {path}")
        print(archive.name, expected, flush=True)


def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("work", type=Path, help="Contains xwin-cache and windows/php-<version>/{runtime,devel}")
    ap.add_argument("--headers-only", action="store_true")
    args = ap.parse_args()
    work = args.work.resolve(strict=True)
    version = re.search(r"\$version = '([^']+)'", (WINDOWS / "build-runtime.ps1").read_text())[1]
    base = work / "windows" / f"php-{version}"
    verify(base, version)
    xwin = work / "xwin-cache"
    # PHP uses another spelling of the same case-insensitive SDK header.
    um = xwin / "xwin/sdk/include/um"
    if not um.resolve().is_relative_to(work):
        raise ValueError("Use a local copy of the xwin cache")
    alias = um / "Ws2tcpip.h"
    if not alias.exists():
        alias.symlink_to(next(p.name for p in um.iterdir() if p.name.lower() == alias.name.lower()))
    includes = base / "devel" / f"php-{version}-devel-vs17-x64" / "include"
    folders = [str(includes / sub) for sub in (".", "main", "Zend", "TSRM", "ext")]
    flags = re.search(r"CFLAGS = '([^']+)'", (WINDOWS / "build-sdk.ps1").read_text())[1]
    target = work / "win-sdk-target"
    env = dict(os.environ, PHP_INCLUDE_DIRS=os.pathsep.join(folders), PHP_LIB_DIR=str(base / "runtime"),
               PHP_LINK_KIND="static", PHP_LINK_NAME="php8embed", CFLAGS=flags, XWIN_CACHE_DIR=str(xwin),
               CARGO_TARGET_DIR=str(target), CARGO_NET_OFFLINE="true", CARGO_BUILD_JOBS="1")
    paths = [xwin / "xwin/crt/include", *(um.parent / sub for sub in ("ucrt", "um", "shared", "winrt"))]
    run(["clang-cl", "--target=" + TARGET, *flags.split(), *["/I" + d for d in folders],
         *["/imsvc" + str(d) for d in paths], "/Zs", "runtime/php_bridge.c"], env)
    if args.headers_only:
        return
    cmd = ["cargo", "xwin", "build", "--locked", "--offline", "--release", "--target", TARGET]
    run([*cmd, "--bin", "surface", "--bin", "surface-app"], env)
    out = target / TARGET / "release"
    shutil.copy2(out / "surface-app.exe", out / "surface-full.exe")
    config = run(["php", "scripts/prepare-nsh.php", "--features", ""], env,
                 text=True, stdout=sp.PIPE).stdout
    if not json.loads(config):
        raise ValueError("Missing NSH overlay")
    run([*cmd, "--config", "paths=" + config.strip(), "--no-default-features", "--bin", "surface-app"], env)
    shutil.copy2(out / "surface-app.exe", out / "surface-core.exe")
    sp.run([*cmd, "--target-dir", target], env=env, cwd=WINDOWS / "installer", check=True)
    for name in ("surface", "surface-full", "surface-core", "surface-pack", "surface-setup"):
        path = out / (name + ".exe")
        print(path, hashlib.sha256(path.read_bytes()).hexdigest())


if __name__ == "__main__":
    main()
