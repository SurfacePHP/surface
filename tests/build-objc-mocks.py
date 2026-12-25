#!/usr/bin/env python3
"""Build a private GNUstep prefix for Objective-C unit tests on Linux. No system installation."""
import argparse
import hashlib
import os
from pathlib import Path
import re
import shutil
import subprocess as sp
import tarfile
import urllib.request


# Upstream release tarballs. SHA-256 from FreeBSD ports distinfo for libobjc2
# and robin-map, and the GNUstep release asset digests for make and base.
SOURCES = {
    "libobjc2-v2.3": (
        "https://codeload.github.com/gnustep/libobjc2/tar.gz/refs/tags/v2.3",
        "5ead2276b42a534ac40437ce53b2231320b985539dc325453d93874be8d92869"),
    "robin-map-v1.4.1": (
        "https://codeload.github.com/Tessil/robin-map/tar.gz/refs/tags/v1.4.1",
        "0e3f53a377fdcdc5f9fed7a4c0d4f99e82bbb64175233bd13427fef9a771f4a1"),
    "gnustep-make-2.9.4": (
        "https://github.com/gnustep/tools-make/releases/download/make-2_9_4/gnustep-make-2.9.4.tar.gz",
        "b956b89d1c1f7aac57da8a20058058b112ed8cf929807ea9f71a47163010e5dd"),
    "gnustep-base-1.32.0": (
        "https://github.com/gnustep/libs-base/releases/download/base-1_32_0/gnustep-base-1.32.0.tar.gz",
        "65222e80a9f2afec40da2f1080f0c66a65a065706398ad6d87a0f7c127ca629e"),
}


def fetch(cache, name, allow_download):
    url, expected = SOURCES[name]
    path = cache / f"{name}.tar.gz"
    if not path.exists() and allow_download:
        with urllib.request.urlopen(url, timeout=90) as source:
            if not source.geturl().startswith("https://"):
                raise RuntimeError("Expected HTTPS")
            archive = source.read(8 << 20)
        if hashlib.sha256(archive).hexdigest() != expected:
            raise ValueError(f"Unexpected SHA-256 for {url}")
        with path.open("xb") as out:
            out.write(archive)
    if not path.is_file() or hashlib.sha256(path.read_bytes()).hexdigest() != expected:
        raise ValueError(f"Provide {path} ({expected}) or use --download with an empty cache")
    print(url, expected, flush=True)
    return path


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("work", type=Path, help="New build directory without spaces or shell metacharacters")
    parser.add_argument("--cache", type=Path, help="Directory with verified upstream tarballs")
    parser.add_argument("--download", action="store_true", help="Download missing tarballs from upstream")
    parser.add_argument("-j", type=int, default=2, choices=range(1, 9))
    args = parser.parse_args()
    work = args.work.resolve()
    if not re.fullmatch(r"[/A-Za-z0-9._-]+", str(work)) or work.exists() or args.work.is_symlink():
        parser.error("Use a fresh directory with a simple path")
    os.umask(0o077)
    work.mkdir(parents=True)
    cache = args.cache.resolve() if args.cache else work / "cache"
    cache.mkdir(parents=True, exist_ok=True)
    for name in SOURCES:
        with tarfile.open(fetch(cache, name, args.download)) as src:
            src.extractall(work, filter="data")
    prefix = work / "prefix"
    home = work / "home"
    home.mkdir()
    env = dict(HOME=str(home), TMPDIR=str(work), PATH=f"{prefix}/bin:" + os.environ["PATH"],
               LANG="C.UTF-8", CC="clang", CXX="clang++", OBJC="clang", OBJCXX="clang++")

    def run(cwd, *cmd):
        print(cwd, *cmd, flush=True)
        sp.run(cmd, cwd=work / cwd, env=env, check=True, timeout=900)

    run(".", "cmake", "-S", "libobjc2-2.3", "-B", "build", "-DCMAKE_BUILD_TYPE=Release",
        f"-DCMAKE_INSTALL_PREFIX={prefix}", "-DGNUSTEP_INSTALL_TYPE=NONE", "-DTESTS=OFF",
        "-DFETCHCONTENT_FULLY_DISCONNECTED=ON", f"-DFETCHCONTENT_SOURCE_DIR_ROBINMAP={work}/robin-map-1.4.1")
    run(".", "cmake", "--build", "build", "--target", "install", "-j", str(args.j))
    linker = "lld" if shutil.which("ld.lld") else "gold"
    env.update(LD_LIBRARY_PATH=f"{prefix}/lib", PKG_CONFIG_PATH=f"{prefix}/lib/pkgconfig",
               CPPFLAGS=f"-I{prefix}/include", LDFLAGS=f"-fuse-ld={linker} -L{prefix}/lib -Wl,-rpath,{prefix}/lib")
    make = "gnustep-make-2.9.4"
    run(make, "./configure", f"--prefix={prefix}", "--with-layout=fhs", "--disable-importing-config-file",
        f"--with-config-file={prefix}/etc/GNUstep.conf", "--with-library-combo=ng-gnu-gnu",
        "--enable-objc-arc", "--with-runtime-abi=gnustep-2.0")
    run(make, "make", "install")
    env.update(GNUSTEP_MAKEFILES=f"{prefix}/share/GNUstep/Makefiles",
               GNUSTEP_CONFIG_FILE=f"{prefix}/etc/GNUstep.conf")
    for domain in ("LOCAL", "SYSTEM"):
        for kind in ("LIBRARIES", "HEADERS", "TOOLS", "LIBRARY"):
            path = sp.check_output([prefix / "bin/gnustep-config", f"--variable=GNUSTEP_{domain}_{kind}"],
                                   cwd=work, env=env, text=True).strip()
            if not path or not Path(path).resolve().is_relative_to(prefix):
                raise ValueError(f"Unexpected GNUstep {domain} {kind}: {path}")
    base = "gnustep-base-1.32.0"
    # GNUstep's configure probe deliberately assigns an NSString literal to
    # FooConstantString to run its ABI check. Clang 16+ diagnoses the assignment.
    env["CFLAGS"] = "-O2 -Wno-error=incompatible-pointer-types"
    run(base, "./configure", f"--prefix={prefix}", "--disable-libdispatch")
    env.pop("CFLAGS")
    run(base, "make", f"-j{args.j}")
    run(base, "make", "install")
    print(f"Objective-C test prefix: {prefix}")


if __name__ == "__main__":
    main()
