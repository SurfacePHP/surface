"""Resolve trusted Apple probe inputs from a checkout, installation or local kit."""
from contextlib import contextmanager
import hashlib
import json
from pathlib import Path, PurePosixPath
import re
import stat
import tempfile
import zipfile


ROOT = Path(__file__).resolve().parents[1]


def digest(path):
    with path.open("rb") as src:
        return hashlib.file_digest(src, "sha256").hexdigest()


def extract(catalog, slug, entry, target):
    version = entry["version"]
    if not re.fullmatch(r"[a-z][a-z0-9-]+", slug) or not re.fullmatch(r"\d+\.\d+\.\d+(?:-(?:beta|rc)\.[1-9]\d*)?", version):
        raise ValueError("Invalid package name or version: " + slug)
    archive = catalog / "packages" / f"{slug}-{version}.zip"
    if archive.is_symlink() or not archive.resolve().is_relative_to(catalog) or digest(archive) != entry["sha256"]:
        raise ValueError("Unexpected package archive: " + slug)
    with zipfile.ZipFile(archive) as items:
        manifest = json.loads(items.read("composer.json"))
        if manifest["name"] != "surfacephp/" + slug or manifest["version"] != version:
            raise ValueError("Mismatched Composer package: " + slug)
        size = 0
        for item in items.infolist():
            name = item.filename
            if not name.startswith("native/"):
                continue
            path = PurePosixPath(name)
            size += item.file_size
            if (path.as_posix() != name or ".." in path.parts or "\\" in name or ":" in name
                    or not stat.S_ISREG(item.external_attr >> 16) or size > 32 * 1024 * 1024):
                raise ValueError("Unexpected native source entry: " + slug)
            dest = target / slug / path
            dest.parent.mkdir(parents=True, exist_ok=True)
            with dest.open("xb") as out:
                out.write(items.read(item))


@contextmanager
def packages(plugins, names, report, root=ROOT):
    """A portable export has checks/ and versions.json instead of tests/."""
    if plugins is not None or not (root / "versions.json").is_file():
        directory = (plugins if plugins is not None else root / "plugins").resolve()
        report["source"] = {"directory": str(directory)}
        yield directory
        return

    versions = json.loads((root / "versions.json").read_bytes())
    directory = (root / "catalog").resolve()
    index = directory / "catalog.json"
    if digest(index) != versions["catalogSha256"]:
        raise ValueError("Local catalog SHA-256 mismatch")
    catalog = json.loads(index.read_bytes())
    if catalog["schema"] != 1 or catalog["sdk"] != versions["sdk"]:
        raise ValueError("Wrong local catalog version")
    selected = {}
    report["source"] = {"catalog": str(index), "sha256": versions["catalogSha256"], "packages": selected}
    with tempfile.TemporaryDirectory(prefix="Surface Apple inputs ") as temp:
        target = Path(temp)
        for slug in names:
            entry = catalog["packages"]["surfacephp/" + slug]
            if entry["version"] != versions["plugins"][slug]:
                raise ValueError("Wrong plugin version: " + slug)
            extract(directory, slug, entry, target)
            selected[slug] = {"version": entry["version"], "sha256": entry["sha256"]}
        yield target
