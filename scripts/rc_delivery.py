"""Offline consistency checks for public SDK releases downloaded with rc_artifacts.py."""
import argparse
import hashlib
import json
from pathlib import Path, PurePosixPath
import re
import runpy
import stat
import tarfile
import zipfile

from rc_artifacts import LIMIT, ROOT, check_path, digest, require, validate_catalog
from rc_evidence import desktop_abi, load, sha, source_hashes, windows_runtime
import rc_installed


TARGETS = {"linux-x64": "linux-sdk", "windows-x64": "windows-sdk", "macos-arm64": "macos-native-smoke"}
COMPOSER = "04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec"
STUDIO_WORKER = "e4ed9e9743ce64e1ec55d4c03935b50a1a604d20bc39eed10d632499f91940a0"
# The template comes from the separately pinned Studio revision. The SDK
# packager changes only the release URL; retain the original signature check.
STUDIO_TEMPLATE = "d49f19b89ac027e76d1448e1cca3cb8c86cda05f4a26c275ded85bdd61650da8"
STUDIO_URL = b"https://github.com/SurfacePHP/surface/releases/download/v"
DENIED = re.compile(
    r"(?:^|/)(?:\.env(?:\.[^/]*)?|\.git|\.surface|node_modules|__pycache__|auth\.json|"
    r"google-services\.json|GoogleService-Info\.plist|id_(?:rsa|ed25519)|"
    r"[^/]*\.(?:key|pem|jks|keystore|pfx|p8|p12|mobileprovision|apk|aab|ipa|pyc|log))(?=/|$)", re.I)
EXECUTABLES = {
    "linux-x64": ("surface", "surface.bin", "surface-core.bin", "surface-native.bin", "surface-web.bin",
                  "php.bin", "surface-watch", "app-launcher.sh", "android/build-apk.sh",
                  "android/surface-android-libraries"),
    "macos-arm64": ("surface", "surface-core.bin", "Surface.app/Contents/MacOS/php",
                    "Surface.app/Contents/MacOS/surface.bin", "Surface.app/Contents/MacOS/surface"),
    "windows-x64": (),
}


def files(folder):
    require(folder.is_dir() and not folder.is_symlink(), "Expected a plain release folder")
    result = {}
    for path in sorted(folder.rglob("*")):
        name = check_path(path.relative_to(folder).as_posix())
        require(not path.is_symlink() and (path.is_dir() or path.is_file()) and not DENIED.search(name),
                "Unexpected release entry: " + name)
        if path.is_file():
            result[name] = digest(path)
    return result


def archive_files(z):
    """Reject ambiguous names, embedded plugins and non-files. Read every entry through its CRC."""
    hashes, names, total = {}, set(), 0
    for info in z.infolist():
        name = check_path(info.orig_filename)
        total += info.file_size
        mode = info.external_attr >> 16
        require(name == info.orig_filename and name.casefold() not in names and not DENIED.search(name)
                and not name.startswith(("plugins/", "packages/"))
                and not re.search(r"(?:^|/)(?:lib)?surface_plugin_\w+\.(?:so|dylib|dll)$", name, re.I)
                and stat.S_IFMT(mode) in (0, stat.S_IFREG) and not mode & 0o7000
                and total <= LIMIT and len(names) < 30000, "Unexpected SDK entry: " + name)
        names.add(name.casefold())
        with z.open(info) as stream:
            hashes[name] = hashlib.file_digest(stream, "sha256").hexdigest()
    require(hashes and not any(str(parent) in hashes for name in hashes for parent in PurePosixPath(name).parents),
            "Empty SDK or file used as a directory")
    return hashes, total


def template(data, version):
    url = STUDIO_URL + version.encode()
    require(data.count(url + b"\n") == 1 and data.count(STUDIO_URL) == 1 and
            sha(data.replace(url, STUDIO_URL + b"0.6.0")) == STUDIO_TEMPLATE,
            "Unexpected Studio SDK URL, verifier or build template")


def source_map(target):
    result = {name + ".php": "scripts/" + name + ".php" for name in (
        "cli", "plugins", "local-plugins", "mobile", "watch-project", "update-sdk", "studio",
        "preview-server", "preview-worker", "plugin", "build")}
    result["templates/app.php"] = "templates/app.php"
    if target == "linux-x64":
        result["surface"] = "scripts/surface-cli.sh"
        for name in ("app-launcher.sh", "project.php", "android-release.php", "android-release.sh"):
            result[name] = "scripts/" + name
        result["sdk/web-router.php"] = "runtime/web-router.php"
        for name in ("appimage-flatpak/package.sh", "appimage-flatpak/apprun.sh",
                     "appimage-flatpak/flatpak-launcher.sh", "appimage-flatpak/surface.svg",
                     "deb-rpm/package.sh", "pacman/package.sh"):
            result["linux/" + name] = "platform/linux/" + name
    elif target == "windows-x64":
        for name in ("surface.cmd", "surface.ps1", "windows-php.ps1", "php.ini", "windows-build.php", "sign.ps1", "package.ps1"):
            result[name] = "platform/windows/" + name
    elif target == "macos-arm64":
        result.update({"surface": "platform/macos/surface.sh", "package.php": "platform/macos/package.php",
                       "build-ios.sh": "platform/macos/build-ios.sh"})
    else:
        raise ValueError("Unknown candidate target")
    prefix = "Surface.app/Contents/Resources/sdk/" if target == "macos-arm64" else "sdk/"
    result[prefix + "autoload.php"] = "autoload.php"
    excluded = {"Container.php", "ContainerException.php", "ContainerNotFoundException.php"}
    for path in (ROOT / "src").rglob("*.php"):
        if path.name not in excluded:
            name = path.relative_to(ROOT).as_posix()
            result[prefix + name] = name
    return result


def ios_builder(stream):
    expected = {p.relative_to(ROOT).as_posix(): p for p in
                runpy.run_path(str(ROOT / "platform/macos/stage-ios.py"))["sources"]()}
    require("platform/apple/archive-ipa.sh" in expected, "Missing IPA archiver")
    with tarfile.open(fileobj=stream, mode="r|gz") as archive:
        for item in archive:
            require(item.isreg() and item.name in expected and item.mode ==
                    (0o755 if item.name.endswith(".sh") else 0o644), "Unexpected iOS builder entry")
            path = expected.pop(item.name)
            require(item.size == path.stat().st_size and
                    hashlib.file_digest(archive.extractfile(item), "sha256").hexdigest() == digest(path),
                    "Changed iOS builder source: " + item.name)
    require(not expected, "Incomplete iOS builder")


def sdk_contents(sdk, target, pins, catalog):
    with zipfile.ZipFile(sdk) as z:
        entries, total = archive_files(z)
        for name, value in {
            "sdk-version": pins["sdk"], "studio/studio-version": pins["sdk"],
            "studio/component-version": pins["studio"], "catalog.sha256": catalog,
            "studio/studio-revision": (ROOT / "scripts/studio-revision").read_text().strip(),
        }.items():
            require(z.read(name).decode().strip() == value, "Wrong SDK pin: " + name)
        for name in EXECUTABLES[target]:
            require((z.getinfo(name).external_attr >> 16) & 0o100, "Missing executable permission: " + name)
        if target == "windows-x64":
            for name in ("surface-core.exe", "surface-native.exe", "surface-app.exe", "php.exe", "php8.dll",
                          "surface-pack.exe", "surface-setup.exe", "ext/php_mbstring.dll", "ext/php_pdo_sqlite.dll"):
                with z.open(name) as exe:
                    require(exe.read(2) == b"MZ", "Missing Windows executable: " + name)
        require(entries["composer.phar"] == COMPOSER and entries["studio/src/Release.php"] == STUDIO_WORKER,
                "Different Composer or Studio worker")
        ui = z.read("studio/public/build/app.js")
        require(entries["studio/src/Workspace.php"] == "0f75fa8037b770eb54af1fa0aee104e61ce256c03ab6c95b21a87e82a8719b4a"
                and entries["studio/src/Home.php"] == "d4888ece596f335bbac71a8f1e17d5be96d9baa8c39c34ca4c6e155091b579c0"
                and b"desktop-format" in ui and b"Download signature" in ui, "Missing Studio package controls")
        template(z.read("studio/templates/surface-build.yml"), pins["sdk"])
        for name in ("start.php", "mcp.php", "public/index.php", "public/build/app.js",
                     "public/build/app.css", "vendor/autoload.php"):
            require(z.getinfo("studio/" + name).file_size, "Missing Studio file: " + name)
        manifest = load(ROOT / "templates/composer.json") | {"provide": {"surfacephp/surface": pins["sdk"]}}
        require(json.loads(z.read("templates/composer.json")) == manifest and "repositories" not in manifest,
                "Different project template")
        sources = source_map(target)
        for name, source in sources.items():
            require(entries[name] in source_hashes(ROOT / source, target == "windows-x64"), "Stale SDK file: " + source)
        require({p for p in entries if "/sdk/src/" in "/" + p and p.endswith(".php")} ==
                {p for p in sources if "/sdk/src/" in "/" + p}, "Different SDK PHP source set")
        if target == "linux-x64":
            require("web-cli-only" in entries and z.getinfo("android/runtime.zip").compress_type == zipfile.ZIP_STORED
                    and {"android/host-api.jar", "android/res/xml/surface_network_security.xml"} <= entries.keys(),
                    "Incomplete Linux or Android runtime")
        if target == "macos-arm64":
            with z.open("ios-builder.tar.gz") as builder:
                ios_builder(builder)
        assets = json.loads(z.read("plugin-assets.json"))
    return assets, dict(files=len(entries), bytes=total, sources=len(sources),
                        contents=sha(json.dumps(entries, sort_keys=True).encode()))


def companions(target, assets, inventory):
    prefix, ext = {"linux-x64": ("linux/lib", "so"), "macos-arm64": ("macos/arm64/lib", "dylib"),
                   "windows-x64": ("windows/x64/", "dll")}[target]
    expected = {"android/" + abi + "/libsurface_plugin_device.so" for abi in ("arm64-v8a", "x86_64")
                if target == "linux-x64"}
    native = set(assets) - expected
    require(len(native) == 22 and expected <= assets.keys() and all(
        re.fullmatch(re.escape(prefix) + r"surface_plugin_[a-z0-9_]+\." + ext, key) for key in native),
        "Unknown or missing native library")
    for name, value in assets.items():
        require(re.fullmatch("[a-f0-9]{64}", value) and inventory.get(name.replace("/", "-")) == value,
                "Different library: " + name)
    return {name.replace("/", "-") for name in assets}


def release(folder, target, trusted_catalog):
    """Check a single platform. Only the complete workflow gate may authorize a public release."""
    kit = folder / "release"
    pins = load(ROOT / "scripts/component-versions.json")
    version = pins["sdk"]
    require(target in TARGETS and re.fullmatch(r"1\.0\.0-rc\.[1-9][0-9]?", version), "Expected a candidate SDK")
    validate_catalog(trusted_catalog, pins)
    catalog = files(trusted_catalog)
    inventory = files(kit)
    require({k: v for k, v in inventory.items() if k.startswith("catalog/")} == catalog,
            "Different source and platform catalogs")
    archive = f"surface-sdk-{target}.zip"
    manifest = f"install-{target}.txt"
    sdk = kit / archive
    sdk_hash = inventory[archive]
    entry = dict(url=archive, sha256=sdk_hash)
    require(load(kit / "release-index.json") == dict(schema=1, releases=[
        dict(version=version, artifacts={target: entry})]) and
        (kit / manifest).read_bytes() == f"{version} {sdk_hash}\n".encode(), "Wrong SDK manifest or index")
    installers = {"install.sh"}
    if target == "windows-x64":
        installers.add("install.ps1")
    for name in installers:
        require(inventory[name] in source_hashes(ROOT / "installer" / name, target == "windows-x64"),
                "Changed installer: " + name)
    includes = set(catalog) | installers | {manifest, archive, "release-index.json"}
    if target == "linux-x64":
        require(inventory["start-studio.sh"] == digest(ROOT / "scripts/local-kit/start-studio.sh"),
                "Changed Studio launcher")
        includes.add("start-studio.sh")
    pin = catalog["catalog/catalog.json"]
    assets, archive_info = sdk_contents(sdk, target, pins, pin)
    includes.update(companions(target, assets, inventory))
    require(inventory.keys() == includes, "Unexpected release files")
    system = target.split("-")[0]
    abi = desktop_abi(folder, system, assets, version)
    smoke = load(folder / (system + "-result.json"))
    require(smoke == dict(ok=True, platform=system, classCount=1, animation=True) and
            smoke["ok"] is True and smoke["animation"] is True and type(smoke["classCount"]) is int,
            "Wrong native smoke result")
    result = dict(target=target, version=version, sdk=sdk_hash, catalog=pin, assets=assets,
                  archive=archive_info, abi=abi, smoke=smoke, release=inventory)
    if system == "windows":
        result["portable"] = windows_runtime(load(folder / "runtime.json"), sdk, assets)
    if system == "linux":
        contracts = folder / "contracts.jsonl"
        rows = [json.loads(line) for line in contracts.read_bytes().splitlines()]
        require(len(rows) == 146 and all(ok is True and error is None and name for name, ok, error in rows)
                and rows[-1][0] == "complete" and all(row[0] != "complete" for row in rows[:-1])
                and digest(contracts) == "b621d31bc69c4c50ea4f6f877796ad7612c98db001da4f77f8c2e24338bb4caf",
                "Missing or changed native contract observations")
        result["contracts"] = dict(count=len(rows) - 1, sha256=digest(contracts))
        result["projects"] = rc_installed.public_projects(kit, load(folder / "plugins/results.json"))
    return result


def installed(suite, commit, candidate, folder):
    """Recompute the portable part of the report and bind it to the in-job log verification."""
    result = rc_installed.check(suite, commit, candidate, folder)
    report = folder / "verified.json"
    require(not report.is_symlink() and report.read_bytes() == (json.dumps(result, sort_keys=True, indent=2)
                                                               + "\n").encode(), "Different installed observations")
    return dict(verified=digest(report), result=result)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("target", choices=TARGETS)
    parser.add_argument("candidate", type=Path, help="Downloaded platform artifact data")
    parser.add_argument("catalog", type=Path, help="Verified rc-catalog artifact data from the same commit")
    parser.add_argument("--report", type=Path, required=True)
    args = parser.parse_args()
    data = release(args.candidate, args.target, args.catalog)
    with args.report.open("x") as f:
        json.dump(data, f, indent=2, sort_keys=True)
        f.write("\n")
    print(args.target, data["version"], data["sdk"], data["archive"]["files"], "SDK files,",
          len(data["assets"]), "native libraries")
    print("Release report SHA-256:", digest(args.report))


if __name__ == "__main__":
    main()
