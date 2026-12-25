"""Shared Android build settings for isolated acceptance projects."""
import hashlib
import json
import re
import struct
import zipfile


RUNTIME_LIBRARIES = tuple(f"lib/{abi}/lib{name}.so" for abi in ("arm64-v8a", "x86_64") for name in ("nsh", "php"))


def compressed_member(stream, entry):
    """Hash only the compressed data. Signing and zipalign can move or pad the local header."""
    stream.seek(entry.header_offset)
    header = stream.read(30)
    if len(header) != 30 or header[:4] != b"PK\x03\x04":
        raise ValueError("Invalid ZIP header: " + entry.filename)
    stream.seek(sum(struct.unpack_from("<HH", header, 26)), 1)
    digest = hashlib.sha256()
    remaining = entry.compress_size
    while remaining:
        chunk = stream.read(min(remaining, 65536))
        if not chunk:
            raise ValueError("Truncated member: " + entry.filename)
        digest.update(chunk)
        remaining -= len(chunk)
    return {"method": entry.compress_type, "bytes": entry.compress_size, "sha256": digest.hexdigest()}


def runtime_members(file, *, template=False):
    with zipfile.ZipFile(file) as archive, file.open("rb") as stream:
        names = archive.namelist()
        if template and sorted(names) != sorted(RUNTIME_LIBRARIES):
            raise ValueError("Unexpected Android runtime file set")
        if any(names.count(name) != 1 or archive.getinfo(name).file_size == 0 for name in RUNTIME_LIBRARIES):
            raise ValueError("Incomplete or ambiguous Android runtime")
        return {name: compressed_member(stream, archive.getinfo(name)) for name in RUNTIME_LIBRARIES}


def template_runtime(folder):
    archive, index = folder / "runtime.zip", folder / "runtime.json"
    if not archive.exists() and not index.exists():
        # Older SDKs stage their own uncompressed libraries.
        if not all((folder / name).is_file() for name in RUNTIME_LIBRARIES):
            raise ValueError("Missing Android runtime template")
        return {}
    if not archive.is_file() or not index.is_file() or (folder / "lib").exists():
        raise ValueError("Incomplete or mixed Android template")
    manifest = json.loads(index.read_bytes())
    with archive.open("rb") as stream:
        if (hashlib.file_digest(stream, "sha256").hexdigest() != manifest["sha256"]
                or set(manifest["libraries"]) != set(RUNTIME_LIBRARIES)):
            raise ValueError("Changed Android runtime template")
    return runtime_members(archive, template=True)


def verify_runtime(apk, expected):
    if not expected:
        return None
    actual = runtime_members(apk)
    if actual != expected:
        raise ValueError("APK runtime payload differs from the SDK's precompressed libraries")
    return hashlib.sha256(json.dumps(actual, sort_keys=True).encode()).hexdigest()


def dex_definitions(data):
    """Read class_def_item indices in a standard little-endian D8 output."""
    if (len(data) < 112 or not re.fullmatch(rb"dex\n0(?:3[5-9]|40)\0", data[:8])
            or struct.unpack_from("<3I", data, 32) != (len(data), 112, 0x12345678)):
        raise ValueError("Invalid or unsupported DEX header")

    def table(offset, stride):
        size, base = struct.unpack_from("<II", data, offset)
        if base + stride * size > len(data) or (size and base < 112):
            raise ValueError("Invalid DEX table")
        return size, base

    strings, string_ids = table(56, 4)
    types, type_ids = table(64, 4)
    count, classes = table(96, 32)
    for i in range(count):
        kind, = struct.unpack_from("<I", data, classes + 32 * i)
        if kind >= types:
            raise ValueError("Invalid DEX class index")
        key, = struct.unpack_from("<I", data, type_ids + 4 * kind)
        if key >= strings:
            raise ValueError("Invalid DEX descriptor index")
        start, = struct.unpack_from("<I", data, string_ids + 4 * key)
        # Skip the variable-width UTF-16 length preceding the MUTF-8 string.
        for pos in range(start, min(start + 5, len(data))):
            if data[pos] < 128:
                start = pos + 1
                break
        else:
            raise ValueError("Invalid DEX string length")
        end = data.find(b"\0", start)
        if end <= start:
            raise ValueError("Invalid DEX descriptor")
        yield data[start:end]


def verify_dex(archive, plugins, *, scanner=None):
    """Require one definition per host interface and selected class across all DEX files."""
    host = "dev.surfacephp.app.SurfacePlugin"
    required = {host, host + "$WindowProtection", *plugins}
    wanted = {("L" + name.replace(".", "/") + ";").encode(): 1 for name in required}
    if scanner is not None:
        wanted[b"Lcom/google/zxing/MultiFormatReader;"] = int(scanner)
    found = dict.fromkeys(wanted, 0)
    files = [item for item in archive.infolist() if re.fullmatch(r"classes\d*\.dex", item.filename)]
    if {item.filename for item in files} != {"classes.dex", *(f"classes{i}.dex" for i in range(2, len(files) + 1))}:
        raise ValueError("Missing or duplicate Android DEX file")
    for item in files:
        data = archive.read(item)
        if scanner is False and b"Lcom/google/zxing/MultiFormatReader;" in data:
            raise ValueError("Unexpected scanner dependency")
        for name in dex_definitions(data):
            if name in found:
                found[name] += 1
        del data
    for name, number in found.items():
        if number != wanted[name]:
            raise ValueError(f"Expected {wanted[name]} definitions of {name.decode()} in DEX, found {number}")
    return len(files)


def version_code(version):
    """Use the same prerelease slots as apps/surface-go/version.sh."""
    match = re.fullmatch(r"(0|[1-9]\d{0,2})\.(0|[1-9]\d?)\.(0|[1-9]\d?)(?:-(beta|rc)\.([1-9]\d?))?",
                         version, re.ASCII)
    if not match:
        raise ValueError("Unexpected Android release version " + version)
    major, minor, patch, stage, index = match.groups()
    code = (int(major) * 10000 + int(minor) * 100 + int(patch)) * 200
    return str(code + {None: 200, "beta": 0, "rc": 100}[stage] + int(index or 0))


def settings(version):
    return dict(SURFACE_ANDROID_VERSION_NAME=version, SURFACE_ANDROID_VERSION_CODE=version_code(version),
                SURFACE_GRADLE_OFFLINE="1", SURFACE_GRADLE_WORKERS="1",
                JAVA_TOOL_OPTIONS="-XX:ActiveProcessorCount=1 -XX:+UseSerialGC",
                GRADLE_OPTS="-Dorg.gradle.daemon=false -Dorg.gradle.jvmargs=-Xmx1750m")


def verify_badging(badging, env):
    package = badging.partition("\n")[0]
    attrs = {"name": env["SURFACE_ANDROID_APP_ID"], "versionName": env["SURFACE_ANDROID_VERSION_NAME"],
             "versionCode": env["SURFACE_ANDROID_VERSION_CODE"]}
    if not package.startswith("package: ") or any(f"{key}='{value}'" not in package.split()
                                                 for key, value in attrs.items()):
        raise ValueError("Incorrect APK package ID or version")
    return {"versionName": attrs["versionName"], "versionCode": int(attrs["versionCode"])}


def verify_installed(dump, build):
    """Match PackageManager's installed app, without retaining the full device dump."""
    identifiers = re.findall(r"^[ \t]*Package \[([^\]]+)\]", dump, re.M)
    names = re.findall(r"^[ \t]*versionName=(\S+)", dump, re.M)
    codes = re.findall(r"^[ \t]*versionCode=([0-9]+)(?=\s|$)", dump, re.M)
    if identifiers != [build["id"]] or len(names) != 1 or len(codes) != 1:
        raise ValueError("Missing or ambiguous installed package information")
    actual = {"versionName": names[0], "versionCode": int(codes[0])}
    # Early kits recorded the SHA-256 of each APK but did not export the version fields.
    pinned = "versionName" in build or "versionCode" in build
    if pinned and (any(build.get(k) != v for k, v in actual.items()) or version_code(names[0]) != codes[0]):
        raise ValueError("Installed Android version differs from the verified APK")
    return {**actual, "versionPinned": pinned}
