#!/usr/bin/env python3
"""Package the iOS builder from the same working sources as the desktop executable."""
import gzip
from pathlib import Path
import re
import sys
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[2]
# Restrict discovery to source-only directories. In particular, do not walk
# Cargo target trees, development credentials or the SDK's local vendor tree.
INPUTS = (
    "Cargo.toml", "Cargo.lock", "composer.json", "composer.lock", "autoload.php", "LICENSE", "NSH-LICENSE",
    "nsh-backend/Cargo.toml", "nsh-backend/Cargo.lock", "nsh-backend/src/*.rs",
    "runtime/*.rs", "runtime/*.c", "runtime/*.m", "src/*.php", "examples/counter.php",
    "platform/apple/*.php", "platform/apple/*.sh", "platform/apple/smoke.c",
    "platform/apple/plugins/*.php", "platform/apple/plugins/*.sh",
    "platform/apple/plugins/*.h", "platform/apple/plugins/*.m",
    "scripts/cli.php", "scripts/build.php", "scripts/plugins.php", "scripts/mobile.php", "scripts/prepare-nsh.php",
    "resources/fonts/*.ttf", "resources/fonts/*-LICENSE.txt",
)


def sources():
    for pattern in INPUTS:
        matches = [p for p in ROOT.glob(pattern) if not p.name.startswith(".")]
        if not matches:
            raise ValueError("Missing builder input: " + pattern)
        for path in matches:
            if (not path.is_file() or path.resolve() != path
                    or not re.fullmatch(r"[\w.-]+", path.name, flags=re.ASCII)):
                raise ValueError("Invalid builder input: " + str(path))
            yield path


def build(output):
    with tempfile.TemporaryDirectory(dir=output.parent) as work:
        temp = Path(work) / "builder"
        with temp.open("xb") as raw, gzip.GzipFile(filename="", mode="wb", mtime=0, fileobj=raw) as compressed:
            with tarfile.open(fileobj=compressed, mode="w") as archive:
                for source in sorted(sources()):
                    entry = tarfile.TarInfo(source.relative_to(ROOT).as_posix())
                    entry.size = source.stat().st_size
                    entry.mode = 0o755 if source.suffix == ".sh" else 0o644
                    entry.mtime = 946684800
                    with source.open("rb") as stream:
                        archive.addfile(entry, stream)
        temp.replace(output)


if __name__ == "__main__":
    build(Path(sys.argv[1]))
