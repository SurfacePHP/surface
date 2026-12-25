#!/usr/bin/env python3
"""Copy only companion files explicitly pinned by the SDK, without walking the release directory."""
import hashlib
import json
from pathlib import Path
import re
import sys
import zipfile


def collect(release, output):
    def add(path, expected):
        source = release / path
        if source.is_symlink() or not source.resolve().is_relative_to(release):
            raise ValueError(f"Unexpected symlink: {path}")
        data = source.read_bytes()
        if hashlib.sha256(data).hexdigest() != expected:
            raise ValueError(f"SHA-256 mismatch: {path}")
        entry = zipfile.ZipInfo(path, (2000, 1, 1, 0, 0, 0))
        entry.external_attr = 0o100644 << 16
        bundle.writestr(entry, data, compress_type=zipfile.ZIP_DEFLATED)
        return data

    with zipfile.ZipFile(release / "surface-sdk-linux-x64.zip") as sdk, zipfile.ZipFile(output, "x") as bundle:
        catalog = json.loads(add("catalog/catalog.json", sdk.read("catalog.sha256").decode().strip()))
        if catalog["schema"] != 1 or catalog["sdk"] != sdk.read("sdk-version").decode().strip():
            raise ValueError("Unexpected SDK version")
        for name, item in sorted(catalog["packages"].items()):
            if not re.fullmatch("surfacephp/[a-z][a-z0-9-]+", name) or not re.fullmatch(
                    r"\d+\.\d+\.\d+(-(beta|rc)\.[1-9]\d*)?", item["version"]) or item["native"]:
                raise ValueError("Expected a public Composer artifact")
            add(f"catalog/packages/{name.split('/')[1]}-{item['version']}.zip", item["sha256"])
        for key, digest in sorted(json.loads(sdk.read("plugin-assets.json")).items()):
            if not re.fullmatch(r"(linux|android/(arm64-v8a|x86_64))/libsurface_plugin_[a-z0-9_]+\.so", key):
                raise ValueError("Unexpected native library")
            add(key.replace("/", "-"), digest)
        print(f"{len(bundle.namelist())} verified offline files")


if __name__ == "__main__":
    collect(Path(sys.argv[1]).resolve(), Path(sys.argv[2]))
