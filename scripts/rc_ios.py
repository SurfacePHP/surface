"""Match iOS simulator observations to the original counter and Surface Go bundles."""
import argparse
import json
import math
from pathlib import Path
import plistlib
import re
import runpy
import stat
import struct
import uuid
import zipfile

from rc_artifacts import LIMIT, ROOT, check_path, digest, require
from rc_evidence import HEX, TESTS, load, sha
from android_build import version_code
import ios_simulator


OPERATIONS = {
    "device": "info", "camera": "isAvailable", "biometrics": "isAvailable", "permissions": "status",
    "network": "status", "force_update": "check", "ble": "state", "nfc": "available",
    "text_to_speech": "isSpeaking", "screenshots": "isProtected", "background_tasks": "drain", "shortcuts": "ids",
}
PROJECT = "surface-app/app/project/"
LAUNCHER = PROJECT + "app.php"
TRANSPORT = "surface-app/src/PreviewTransport.php"
PROBE = PROJECT + "probe.php"
CLASSES = {key: f"Surface\\{slug}\\{slug}" for key in OPERATIONS
           for slug in [key.title().replace("_", "")]}


def probe_launcher():
    return sha((ROOT / "apps/surface-go/app.php").read_bytes() + b"\nrequire __DIR__ . '/probe.php';\n")


def executable_uuid(data):
    """Resource-only re-signing changes the Mach-O signature but keeps LC_UUID."""
    require(len(data) >= 32, "Truncated Mach-O header")
    magic, cpu, _, kind, count, size, _, _ = struct.unpack_from("<8I", data)
    require(magic == 0xfeedfacf and cpu == 0x0100000c and kind == 2 and size + 32 <= len(data)
            and 0 < count <= 4096, "Expected a thin ARM64 Mach-O executable")
    pos, ids, platforms = 32, [], []
    for _ in range(count):
        require(pos + 8 <= size + 32, "Truncated load command")
        tag, length = struct.unpack_from("<II", data, pos)
        require(length >= 8 and length % 8 == 0 and pos + length <= size + 32, "Invalid load command")
        if tag == 0x1b:
            require(length == 24, "Invalid LC_UUID")
            ids.append(str(uuid.UUID(bytes=data[pos+8:pos+24])))
        if tag == 0x32:
            require(length >= 24, "Invalid LC_BUILD_VERSION")
            platforms.append(struct.unpack_from("<I", data, pos + 8)[0])
        pos += length
    require(pos == size + 32 and len(ids) == 1 and platforms == [7], "Expected one iOS Simulator build")
    return ids[0]


def package_files(z, prefix, pins):
    """These are Composer path mirrors; the source manifests have no injected version."""
    packages = {"surfacephp/" + key: pin for key, pin in pins["plugins"].items() if key != "admob"}
    data = json.loads(z.read(prefix + "vendor/composer/installed.json"))["packages"]
    require(len(data) == len(packages) == 33 and {p["name"]: p["version"] for p in data} == packages,
            "Unexpected Go package versions")
    sources = runpy.run_path(str(ROOT / "scripts/package-catalog.py"))["source_files"]
    mirrors = prefix + "vendor/surfacephp/"
    expected = {}
    for package in packages:
        slug = package.split("/")[1]
        root = ROOT / "plugins" / slug
        for file in sources(root, load(root / "composer.json")):
            expected[mirrors + slug + "/" + file.relative_to(root).as_posix()] = digest(file)
    require({name for name in z.namelist() if name.startswith(mirrors) and not name.endswith("/")} == expected.keys()
            and all(sha(z.read(name)) == value for name, value in expected.items()), "Different Go plugin sources")
    return dict(packages=packages, files=len(expected))


def bundle(path, pins, *, go):
    folder = "SurfacePHP.app/"
    name = "go" if go else "counter"
    with zipfile.ZipFile(path) as z:
        names, total = set(), 0
        for item in z.infolist():
            entry = check_path(item.orig_filename)
            total += item.file_size
            mode = stat.S_IFMT(item.external_attr >> 16)
            require(item.orig_filename.startswith(folder) and entry not in names and total <= LIMIT
                    and mode in (0, stat.S_IFDIR if item.is_dir() else stat.S_IFREG)
                    and not entry.endswith((".mobileprovision", ".p12", ".pem", ".key")),
                    "Unexpected simulator archive entry")
            names.add(entry)
        require(z.testzip() is None, "Corrupt simulator archive")
        info = plistlib.loads(z.read(folder + "Info.plist"))
        require(info["CFBundleIdentifier"] == "dev.surfacephp." + name and info["CFBundleExecutable"] == "surface"
                and info["CFBundleSupportedPlatforms"] == ["iPhoneSimulator"] and info["UIDeviceFamily"] == [1, 2]
                and folder + "_CodeSignature/CodeResources" in names, "Different application or platform")
        with z.open(folder + "surface") as stream:
            binary = executable_uuid(stream.read(1 << 20))
        source = ROOT / ("apps/surface-go" if go else "templates")
        require(sha(z.read(folder + LAUNCHER)) == digest(source / "app.php")
                and sha(z.read(folder + TRANSPORT)) == digest(ROOT / "src/PreviewTransport.php"),
                "Different launcher or preview transport")
        result = dict(uuid=binary, archive=digest(path), sdk=info["DTPlatformVersion"])
        if go:
            project = folder + PROJECT
            require(info["CFBundleVersion"] == version_code(pins["go"])
                    and info["CFBundleShortVersionString"] == pins["go"].partition("-")[0]
                    and z.read(project + "vendor/surface-version.txt").decode().strip() == pins["go"]
                    and all(sha(z.read(project + key)) == digest(source / key)
                            for key in ("Servers.php", "composer.json", "composer.lock")), "Stale Go application")
            result.update(package_files(z, project, pins))
        return result


def png(path):
    with path.open("rb") as file:
        data = file.read(24)
    require(data[:16] == b"\x89PNG\r\n\x1a\n\0\0\0\rIHDR" and path.stat().st_size > 1000
            and min(struct.unpack(">II", data[16:])) >= 320, "Invalid simulator screenshot: " + path.name)
    return digest(path)


def plugins(probe, version):
    values = probe["results"]
    build = int(version_code(version))
    require(probe["operations"] == OPERATIONS and probe["classes"] == CLASSES and values.keys() == OPERATIONS.keys()
            and probe["installed"][PROBE] == digest(TESTS / "runtime/ios-go/plugins.php")
            and probe["installed"][LAUNCHER] == probe_launcher()
            and type(probe["build"]) is int and probe["build"] == build
            and values["force_update"] == dict(installed=build, minimum=1, required=False)
            and values["force_update"]["required"] is False and type(values["force_update"]["minimum"]) is int
            and type(values["force_update"]["installed"]) is int,
            "Unexpected iOS operations or version")
    require(values["device"] == dict(platform="ios", family="unix", architecture="aarch64")
            and values["ble"] == "disconnected" and values["background_tasks"] == [] and values["shortcuts"] == []
            and values["permissions"]["permission"] == "camera"
            and type(values["permissions"]["granted"]) is bool and values["permissions"]["shouldShowRationale"] is False,
            "Unexpected simulator plugin result")
    network = values["network"]
    require(type(network["connected"]) is bool and network["validated"] is None and network["internet"] is None
            and isinstance(network["transports"], list) and type(network["expensive"]) is bool
            and all(type(values[key]) is bool for key in ("camera", "biometrics", "nfc", "text_to_speech", "screenshots")),
            "Invalid network, availability or state result")


def observations(folder, report, original, pins):
    sources = {key: digest(ROOT / "apps/surface-go" / key) for key in ("app.php", "Servers.php")}
    sources["PreviewTransport.php"] = digest(ROOT / "src/PreviewTransport.php")
    require(report["test"] == digest(TESTS / "ios-go.php") and report["simulator"] == digest(TESTS / "simulator.php")
            and report["launch"] == digest(TESTS / "ios_simulator.py") and report["archive"] == original["archive"]
            and report["version"] == pins["go"] and report["original"] == sources
            and report["status"] == "PASS" and report["level"] == "emulator", "Stale Go tests or application")
    plugins(report["plugins"], pins["go"])
    pairs = report["pairing"]
    require(pairs.keys() == {"iPhone", "iPad"} and pairs["iPhone"]["device"] != pairs["iPad"]["device"]
            and report["plugins"]["pid"] != pairs["iPhone"]["pid"], "Missing simulator or new application process")
    for item in [report["plugins"], *pairs.values()]:
        installed = item["installed"]
        require(type(item["pid"]) is int and item["pid"] > 0 and installed["uuid"] == original["uuid"]
                and installed[TRANSPORT] == sources["PreviewTransport.php"] and re.fullmatch(HEX, installed["surface"])
                and re.fullmatch(HEX, installed[LAUNCHER]) and installed[LAUNCHER] != sources["app.php"],
                "Different installed Go binary, transport or test")
    require(pairs["iPhone"]["installed"][LAUNCHER] == pairs["iPad"]["installed"][LAUNCHER]
            != report["plugins"]["installed"][LAUNCHER], "Unmatched instrumented launchers")
    for model, pair in pairs.items():
        device = pair["device"]
        devices = load(folder / "simulators.json")["devices"]
        choices = {runtime: next((item["udid"] for item in items if item["isAvailable"]
                                   and item["name"].startswith(model + " ")), None) for runtime, items in devices.items()}
        runtime = ios_simulator.runtime([key for key, val in choices.items() if val], original["sdk"])
        screens = pair["screens"]
        require(PROBE not in pair["installed"] and re.fullmatch(ios_simulator.UDID, device)
                and choices[runtime] == device and pair["unauthorized"] == 401
                and screens.keys() == {"connected", "reload"}, "Wrong simulator or missing pairing checks")
        size = screens["connected"]["text"].split()[-1]
        require(size in ({"compact"} if model == "iPhone" else {"medium", "expanded", "large"}),
                "Unexpected breakpoint")
        for stage, text in (("connected", "Connected 1 "), ("reload", "Reloaded 2 ")):
            require(screens[stage] == dict(text=text + size, sha256=png(folder / f"{model}-{stage}.png")),
                    "Missing preview or stateful reload evidence")
        require(screens["connected"]["sha256"] != screens["reload"]["sha256"], "Identical simulator screenshots")
    return dict(operations=OPERATIONS, classes=CLASSES, pairing=pairs, level="emulator/PHP API")


def check(folder):
    pins = load(ROOT / "scripts/component-versions.json")
    smoke = load(folder / "ios-result.json")
    area = smoke.pop("safeArea")
    require(smoke == dict(ok=True, platform="ios", classCount=1, animation=True) and smoke["ok"] is True
            and smoke["animation"] is True and type(smoke["classCount"]) is int
            and area.keys() == {"top", "right", "bottom", "left"} and area["top"] > 0
            and all(type(value) in (int, float) and math.isfinite(value) and value >= 0 for value in area.values()),
            "iOS smoke or safe area failed")
    original = bundle(folder / "SurfaceGo.app.zip", pins, go=True)
    counter = bundle(folder / "SurfacePHP.app.zip", pins, go=False)
    require(original["uuid"] != counter["uuid"] and original["sdk"] == counter["sdk"], "Wrong simulator binaries")
    report = folder / "ios-go.json"
    return dict(counter=counter, go=original, report=digest(report), smoke=smoke, safeArea=area,
                screenshots={name: png(folder / name) for name in ("ios.png", "surface-go.png")},
                **observations(folder, load(report), original, pins))


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("folder", type=Path)
    args = parser.parse_args()
    result = check(args.folder)
    with (args.folder / "ios-verified.json").open("x") as stream:
        json.dump(result, stream, sort_keys=True, indent=2)
        stream.write("\n")
    print("Verified iOS simulator smoke and Go:", len(result["go"]["packages"]), "packages,",
          len(result["operations"]), "operations, pairing and reload on", *result["pairing"])
