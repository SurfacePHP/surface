#!/usr/bin/env python3
"""Reassemble a source distribution into a new directory without Git or dependency caches."""
import argparse
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import tarfile
import tempfile


def relative(name):
    path = PurePosixPath(name)
    if (not name or path.is_absolute() or ".." in path.parts or path.as_posix() != name
            or "\\" in name or ":" in name or ".git" in path.parts):
        raise ValueError(f"Invalid path: {name!r}")
    return path


def unpack(folder, destination, expected_sdk):
    index = json.loads((folder / "sources.json").read_bytes())
    if index["schema"] != 1 or expected_sdk and expected_sdk != index["sdk"]:
        raise ValueError("Incompatible source manifests")
    total = 0
    for part in index["components"]:
        archive = folder / relative(part["archive"])
        target = destination / relative(part["directory"])
        with archive.open("rb") as stream:
            if hashlib.file_digest(stream, "sha256").hexdigest() != part["sha256"]:
                raise ValueError(f"Archive checksum mismatch: {archive.name}")
            stream.seek(0)
            remaining = dict(part["files"])
            with tarfile.open(fileobj=stream, mode="r:gz") as files:
                for item in files:
                    if not item.isreg() or item.mode not in (0o644, 0o755):
                        raise ValueError(f"Expected regular source files: {archive.name}")
                    name = relative(item.name)
                    data = files.extractfile(item).read()
                    if hashlib.sha256(data).hexdigest() != remaining.pop(item.name):
                        raise ValueError(f"File checksum mismatch: {name}")
                    path = target / name
                    path.parent.mkdir(parents=True, exist_ok=True)
                    with path.open("xb") as output:
                        output.write(data)
                    path.chmod(item.mode)
                    total += 1
            if remaining:
                raise ValueError(f"Incomplete archive: {archive.name}")
    print(f"{folder.name}: {len(index['components'])} components, {total} files, SDK {index['sdk']}")
    return index["sdk"]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("destination", type=Path, help="A new source directory")
    parser.add_argument("--from", dest="sources", type=Path, default=Path(__file__).resolve().parent)
    parser.add_argument("--additional", type=Path, action="append", default=[], help="Another trusted source set")
    args = parser.parse_args()
    os.umask(0o077)
    output = args.destination.absolute()
    if output.exists() or output.is_symlink() or not output.parent.is_dir():
        parser.error("Choose a new directory with an existing parent")
    with tempfile.TemporaryDirectory(dir=output.parent) as temp:
        root = Path(temp) / "root"
        sdk = unpack(args.sources, root, None)
        for additional in args.additional:
            unpack(additional, root, sdk)
        if output.exists() or output.is_symlink():
            raise FileExistsError(output)
        root.rename(output)
    print(f"Restored {output}")


if __name__ == "__main__":
    main()
