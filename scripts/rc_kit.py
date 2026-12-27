"""Build one reproducible offline kit. No tag, release or network operations."""
import argparse
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import runpy
import stat
import tempfile
import time
import zipfile

from rc_artifacts import LIMIT, ROOT, check_path, digest, require, verify
from rc_checks import pinned_source
from rc_delivery import DENIED, TARGETS, installed, release, source_map
from rc_evidence import load, sha, verify_checkout


CHECKS = {
    "linux-x64": ("acceptance.py", "acceptance_process.py", "android_build.py", "package-abi.py",
                  "runtime/package/app.php", "local-release.py"),
    "windows-x64": ("windows-kit.ps1", "runtime/secure-storage/app.php"),
    "macos-arm64": ("apple_probe_sources.py", "macos-probes.m", "macos-probes.py", "ios-probes.m",
                    "ios-probes.py", "ios_simulator.py"),
}
STAMP = (1980, 1, 1, 0, 0, 0)


def encode(data):
    return (json.dumps(data, indent=2, sort_keys=True, ensure_ascii=False) + "\n").encode()


def identity(version, target):
    require(target in TARGETS and re.fullmatch(r"1\.0\.0-rc\.[1-9][0-9]?", version), "Expected an RC platform")
    return f"SurfacePHP-{version}-{target}"


def documents(target):
    mapping = {"checks/" + key: "tests/" + key for key in CHECKS[target]}
    mapping["LICENSE"] = "LICENSE"
    mapping["NSH-LICENSE"] = "NSH-LICENSE"
    mapping["START-HERE.md"] = "scripts/local-kit/" + target + ".md"
    for path in ("docs/release-1.0.0.md", "docs/migration-1.0.md", "docs/compatibility.md",
                 "docs/wiki/Native-API.md", "examples/nsh-shortcut.php"):
        mapping[path] = path
    if target == "linux-x64":
        mapping["verify.sh"] = "scripts/local-kit/verify.sh"
    if target == "macos-arm64":
        for ext in ("h", "m"):
            key = "platform/apple/plugins/SurfaceApplePlugin." + ext
            mapping[key] = key
    return mapping


def member_name(name):
    path = PurePosixPath(name)
    require(check_path(name) == name and name.isascii() and not DENIED.search(name)
            and not re.search(r'[<>"|?*]', name)
            and not any(re.fullmatch(r"(?:con|prn|aux|nul|com[1-9]|lpt[1-9])", p.split(".")[0], re.I)
                        for p in path.parts), "Unsafe kit name")
    return name


def hashes(entries):
    # Reserve this generated file even on case-insensitive filesystems.
    seen, result = {"sha256sums"}, {}
    for name, data in sorted(entries.items()):
        name = member_name(name)
        key = name.casefold()
        require(key not in seen, "Ambiguous kit entry: " + name)
        seen.add(key)
        if isinstance(data, bytes):
            result[name] = sha(data)
        else:
            require(data.is_file() and not data.is_symlink(), "Expected a regular kit file")
            result[name] = digest(data)
    require(result and all(str(p) not in seen for key in seen for p in PurePosixPath(key).parents),
            "File used as directory in kit")
    return result


def sums(values):
    require(values and "SHA256SUMS" not in values and all(
        member_name(k) == k and re.fullmatch("[0-9a-f]{64}", v) for k, v in values.items()), "Invalid checksums")
    return "".join(f"{v}  {k}\n" for k, v in sorted(values.items())).encode()


def mode(name):
    return stat.S_IFREG | (0o755 if name.endswith(".sh") else 0o644)


def verify_archive(path, base, expected):
    require(path.is_file() and not path.is_symlink() and 0 < path.stat().st_size <= LIMIT, "Invalid kit archive")
    manifest = sums(expected)
    expected = expected | {"SHA256SUMS": sha(manifest)}
    with zipfile.ZipFile(path) as z:
        require(not z.comment and z.namelist() == [base + "/" + k for k in sorted(expected)],
                "Wrong kit inventory or file order")
        size = 0
        for name, info in zip(sorted(expected), z.infolist(), strict=True):
            size += info.file_size
            require(size <= LIMIT and info.orig_filename == base + "/" + name and not info.comment and not info.extra
                    and info.date_time == STAMP and info.create_system == 3 and info.external_attr >> 16 == mode(name)
                    and info.compress_type == zipfile.ZIP_STORED and info.flag_bits == 0,
                    "Unexpected kit metadata: " + name)
            with z.open(info) as stream:
                require(hashlib.file_digest(stream, "sha256").hexdigest() == expected[name], "Changed kit file: " + name)
    return dict(name=base + ".zip", bytes=path.stat().st_size, sha256=digest(path), files=len(expected),
                checksums=sha(manifest))


def archive(output, base, entries, *, prepared=None, rate=0):
    """Keep the already compressed SDK, catalog and Studio export intact."""
    require(re.fullmatch(r"SurfacePHP-1\.0\.0-rc\.[1-9][0-9]?-(?:linux-x64|windows-x64|macos-arm64)", base)
            and rate >= 0, "Expected a candidate archive name and nonnegative rate")
    current = hashes(entries)
    expected = current if prepared is None else dict(prepared)
    require(current == expected, "Kit inputs changed after verification")
    manifest = sums(expected)
    dest = output / (base + ".zip")
    require(not dest.exists() and not dest.is_symlink() and not output.is_symlink(), "Choose a fresh destination")
    output.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(dir=output) as tmp:
        stage = Path(tmp) / dest.name
        with zipfile.ZipFile(stage, "x", compression=zipfile.ZIP_STORED) as z:
            for name, data in sorted((entries | {"SHA256SUMS": manifest}).items()):
                info = zipfile.ZipInfo(base + "/" + name, STAMP)
                info.create_system = 3
                info.external_attr = mode(name) << 16
                info.file_size = len(data) if isinstance(data, bytes) else data.stat().st_size
                with z.open(info, "w") as out:
                    if isinstance(data, bytes):
                        out.write(data)
                    else:
                        with data.open("rb") as src:
                            while block := src.read(256 * 1024):
                                out.write(block)
                                if rate:
                                    time.sleep(len(block) / (rate << 20))
        result = verify_archive(stage, base, expected)
        os.link(stage, dest)
    return result


def receipts(root, source, run, pins, required):
    require(run > 0 and pins.keys() == set(required) and not root.is_symlink(), "Unexpected artifact set")
    contents, origins = {}, {}
    for name, pin in sorted(pins.items()):
        require(re.fullmatch("[a-f0-9]{64}", pin), "Supply a recorded receipt SHA-256")
        entry = verify(root / name, name, source["sha"], pin, tree=source["tree"], run=run)
        require(entry["version"] == source["version"] and entry["branch"] == source["branch"],
                "Different version or branch")
        contents[name] = root / name / "data"
        origins[name] = dict(artifact=entry["artifact"], job=entry["job"], receipt=pin)
    return contents, origins


def prepare(snapshot, source, target, run, roots):
    """Use only the allowlisted release directory, checked source files and one Studio export."""
    platform = roots[TARGETS[target]]
    tested = release(platform, target, roots["rc-catalog"])
    require(source["version"] == tested["version"] and tested["target"] == target, "Wrong platform or version")
    files = {name: platform / "release" / name for name in tested["release"]}
    docs = documents(target)
    sources = set(docs.values()) | set(source_map(target).values()) | {
        "scripts/component-versions.json", "scripts/studio-revision", "scripts/package-sdk-release.php",
        "scripts/studio-catalog.php", "scripts/studio-formats.patch", "installer/install.sh", "tests/desktop-probes.py", "tests/package-abi.py",
    }
    if target == "windows-x64":
        sources.add("installer/install.ps1")
        sources.update(path.relative_to(ROOT).as_posix() for path in (ROOT / "platform/windows/installer").rglob("*.rs")
                       if "target" not in path.parts)
        sources.update("platform/windows/installer/" + path for path in ("Cargo.toml", "Cargo.lock", ".cargo/config.toml"))
    elif target == "macos-arm64":
        sources.add("platform/macos/stage-ios.py")
        sources.update(path.relative_to(ROOT).as_posix()
                       for path in runpy.run_path(str(ROOT / "platform/macos/stage-ios.py"))["sources"]())
    else:
        sources.update(("tests/studio-browser.php", "tests/studio-browser.mjs", "tests/linux-app-formats.sh"))
    pins = load(ROOT / "scripts/component-versions.json")
    sources.update("plugins/" + key + "/composer.json" for key in pins["plugins"])
    verified = verify_checkout(snapshot, source["sha"], sources)
    result = dict(target=target, source=source, run=run, sdk=tested["sdk"], catalog=tested["catalog"],
                  inputs=verified, assets=tested["assets"])
    require(not docs.keys() & files.keys(), "Metadata would overwrite a tested payload")
    files.update({name: ROOT / path for name, path in docs.items()})
    if target == "linux-x64":
        desktop = roots["rc-installed-desktop"]
        observations = installed("desktop", source["sha"], platform, desktop)
        demo = desktop / "studio/application.zip"
        result["desktop"] = observations["verified"]
        result["demo"] = observations["result"]["demo"]
        require(digest(demo) == result["demo"], "Different Studio demo")
        files["examples/device-linux-x64.zip"] = demo
        with zipfile.ZipFile(demo) as z:
            require(z.testzip() is None and all(not DENIED.search(x.filename) for x in z.infolist()),
                    "Corrupt or unexpected demo file")
            files["examples/device/app.php"] = z.read("Application/app/app.php")
    version = {**pins, "channel": "prerelease", "target": "1.0.0", "abi": 1,
               "studioBase": (ROOT / "scripts/studio-revision").read_text().strip(),
               "catalogSha256": tested["catalog"], "source": {**source, "run": run},
               "platforms": {target: {"url": f"surface-sdk-{target}.zip", "sha256": tested["sdk"]}}}
    files["versions.json"] = encode(version)
    actual = hashes(files)
    require(tested["release"].items() <= actual.items() and all(actual[k] == verified[v] for k, v in docs.items())
            and actual.get("examples/device-linux-x64.zip") == result.get("demo"), "Input changed while preparing kit")
    result["files"] = actual
    return files, result


def build(snapshot, commit, target, run, root, pins, output, *, rate=0):
    source = pinned_source(snapshot, commit)
    base = identity(source["version"], target)
    required = {TARGETS[target], "rc-catalog"}
    if target == "linux-x64":
        required.add("rc-installed-desktop")
    roots, origins = receipts(root, source, run, pins, required)
    entries, result = prepare(snapshot, source, target, run, roots)
    result["origins"] = origins
    result["archive"] = archive(output, base, entries, prepared=result["files"], rate=rate)
    require(result["archive"]["checksums"] == sha(sums(result["files"])), "Inputs changed during packaging")
    return result


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path)
    parser.add_argument("commit")
    parser.add_argument("target", choices=TARGETS)
    parser.add_argument("run", type=int)
    parser.add_argument("artifacts", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--receipt", action="append", required=True, help="artifact=sha256 of receipt.json")
    parser.add_argument("--report", required=True, type=Path)
    parser.add_argument("--mib-per-second", type=int, default=0)
    args = parser.parse_args()
    os.umask(0o077)
    pins = dict(item.split("=", 1) for item in args.receipt)
    require(len(pins) == len(args.receipt) and not args.report.exists() and not args.report.is_symlink(),
            "Duplicate pin or existing report")
    report = build(args.source, args.commit, args.target, args.run, args.artifacts, pins,
                   args.output, rate=args.mib_per_second)
    with args.report.open("xb") as file:
        file.write(encode(report))
    print(report["archive"])
    print("Kit report SHA-256:", digest(args.report))
