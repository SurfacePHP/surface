"""Offline unit tests for simulator evidence. Synthetic headers never count as a launch."""
import copy
import json
from pathlib import Path
import plistlib
import runpy
import struct
import sys
import tempfile
import unittest
import uuid
import zipfile

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts"))
import rc_ios as ios


def header(number, platform=7):
    return (struct.pack("<8I", 0xfeedfacf, 0x0100000c, 0, 2, 2, 48, 0, 0)
            + struct.pack("<II", 0x1b, 24) + uuid.UUID(int=number).bytes
            + struct.pack("<6I", 0x32, 24, platform, 0, 0, 0))


class SimulatorEvidence(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.out = Path(tmp.name)
        self.pins = ios.load(ROOT / "scripts/component-versions.json")
        self.build = int(ios.version_code(self.pins["go"]))
        self.original = dict(archive="e" * 64, uuid=str(uuid.UUID(int=1)), sdk="18.5")

    def archive(self, go):
        name = "go" if go else "counter"
        info = dict(CFBundleIdentifier="dev.surfacephp." + name, CFBundleExecutable="surface", DTPlatformVersion="18.5",
                    CFBundleVersion=str(self.build), CFBundleShortVersionString=self.pins["go"].split("-")[0],
                    CFBundleSupportedPlatforms=["iPhoneSimulator"], UIDeviceFamily=[1, 2])
        root = "SurfacePHP.app/"
        project = root + ios.PROJECT
        folder = ROOT / ("apps/surface-go" if go else "templates")
        path = self.out / ("SurfaceGo.app.zip" if go else "SurfacePHP.app.zip")
        with zipfile.ZipFile(path, "x") as z:
            z.writestr(root, b"")
            z.writestr(root + "Info.plist", plistlib.dumps(info))
            z.writestr(root + "surface", header(1 if go else 2))
            z.writestr(root + "_CodeSignature/CodeResources", b"fixture")
            z.write(ROOT / "src/PreviewTransport.php", root + ios.TRANSPORT)
            z.write(folder / "app.php", root + ios.LAUNCHER)
            if go:
                for key in ("composer.json", "composer.lock", "Servers.php"):
                    z.write(folder / key, project + key)
                z.writestr(project + "vendor/surface-version.txt", self.pins["go"] + "\n")
                z.write(folder / "composer.lock", project + "vendor/composer/installed.json")
                sources = runpy.run_path(str(ROOT / "scripts/package-catalog.py"))["source_files"]
                for slug in self.pins["plugins"].keys() - {"admob"}:
                    plugin = ROOT / "plugins" / slug
                    for file in sources(plugin, ios.load(plugin / "composer.json")):
                        z.write(file, project + "vendor/surfacephp/" + slug + "/" + file.relative_to(plugin).as_posix())
        return ios.digest(path)

    def screenshot(self, name):
        path = self.out / (name + ".png")
        path.write_bytes(b"\x89PNG\r\n\x1a\n\0\0\0\rIHDR" + struct.pack(">II", 1179, 2556) + name.encode() * 600)
        return ios.digest(path)

    def observations(self):
        devices = []
        report = dict(test=ios.digest(ROOT / "tests/ios-go.php"), simulator=ios.digest(ROOT / "tests/simulator.php"),
                      launch=ios.digest(ROOT / "tests/ios_simulator.py"), version=self.pins["go"], level="emulator",
                      status="PASS", pairing={}, original={}, archive=self.original["archive"])
        for key in ("app.php", "Servers.php"):
            report["original"][key] = ios.digest(ROOT / "apps/surface-go" / key)
        report["original"]["PreviewTransport.php"] = ios.digest(ROOT / "src/PreviewTransport.php")
        installed = {"surface": "f" * 64, "uuid": self.original["uuid"], ios.LAUNCHER: "1" * 64,
                     ios.TRANSPORT: report["original"]["PreviewTransport.php"]}
        values = dict(device=dict(platform="ios", family="unix", architecture="aarch64"),
                      camera=False, biometrics=False, nfc=False, text_to_speech=False, screenshots=False,
                      network=dict(connected=True, transports=[], internet=None, validated=None, expensive=False),
                      force_update=dict(installed=self.build, minimum=1, required=False),
                      permissions=dict(permission="camera", granted=False, shouldShowRationale=False),
                      ble="disconnected", shortcuts=[], background_tasks=[])
        probe = {ios.PROBE: ios.digest(ROOT / "tests/runtime/ios-go/plugins.php"), ios.LAUNCHER: ios.probe_launcher()}
        report["plugins"] = dict(installed=installed | probe, pid=42, results=values, build=self.build,
                                 operations=ios.OPERATIONS.copy(), classes=ios.CLASSES.copy())
        for model, size in [("iPhone", "compact"), ("iPad", "medium")]:
            udid = str(uuid.uuid4())
            devices.append(dict(udid=udid, name=model + " 16", isAvailable=True))
            screens = {key: dict(text=text + size, sha256=self.screenshot(model + "-" + key))
                       for key, text in [("connected", "Connected 1 "), ("reload", "Reloaded 2 ")]}
            report["pairing"][model] = dict(installed=installed | {ios.LAUNCHER: "2" * 64}, pid=46,
                                             device=udid, unauthorized=401, screens=screens)
        (self.out / "simulators.json").write_text(json.dumps(
            dict(devices={"com.apple.CoreSimulator.SimRuntime.iOS-18-5": devices})))
        return report

    def test_simulator_only(self):
        self.assertEqual(ios.executable_uuid(header(1)), self.original["uuid"])
        for data in (b"", header(1)[:-1], header(1, 2), header(1).replace(b"\x1b", b"\x1a"),
                     header(1).replace(b"\x18\0\0\0", b"\0\0\0\0")):
            with self.assertRaises(ValueError):
                ios.executable_uuid(data)

    def test_counter_and_go(self):
        self.archive(False)
        self.original["archive"] = self.archive(True)
        (self.out / "ios-go.json").write_text(json.dumps(self.observations()))
        smoke = dict(ok=True, platform="ios", classCount=1, animation=True, safeArea=dict(top=45, right=0, bottom=35, left=0))
        (self.out / "ios-result.json").write_text(json.dumps(smoke))
        self.screenshot("ios")
        self.screenshot("surface-go")
        result = ios.check(self.out)
        self.assertEqual(len(result["go"]["packages"]), 33)
        self.assertEqual(len(result["operations"]), 12)
        self.assertGreater(result["go"]["files"], 500)
        with zipfile.ZipFile(self.out / "SurfaceGo.app.zip", "a") as z:
            z.writestr("SurfacePHP.app/" + ios.PROJECT + "vendor/surfacephp/admob/composer.json", b"{}")
        with self.assertRaisesRegex(ValueError, "plugin sources"):
            ios.check(self.out)

    def test_altered_observation(self):
        report = self.observations()
        for path, value in [
            ("plugins.operations.device", "other"), ("plugins.results.nfc", 0),
            ("plugins.classes.device", "Surface\\Native"), ("plugins.results.force_update.installed", float(self.build)),
            ("plugins.installed.surface-app/app/project/probe.php", "4" * 64),
            ("plugins.installed.surface-app/app/project/app.php", "4" * 64),
            ("plugins.results.biometrics", 0), ("plugins.results.permissions.granted", 1),
            ("plugins.results.network.expensive", 0),
            ("plugins.results.force_update.required", 0), ("plugins.results.permissions.permission", "location"),
            ("plugins.installed.uuid", str(uuid.uuid4())), ("plugins.results.network.connected", "true"),
            ("plugins.pid", 46), ("pairing.iPad.unauthorized", 200), ("pairing.iPhone.pid", False),
            ("pairing.iPad.device", report["pairing"]["iPhone"]["device"]),
            ("pairing.iPhone.screens.reload.text", "Reloaded 1 compact"),
            ("pairing.iPad.screens.reload.sha256", "0" * 64), ("archive", "4" * 64),
            ("pairing.iPhone.installed.surface-app/src/PreviewTransport.php", "0" * 64),
        ]:
            altered = copy.deepcopy(report)
            row = altered
            # Component names ending in .php are dictionary keys, not separate objects.
            parts = path.removesuffix(".php").split(".")
            for key in parts[:-1]:
                row = row[key]
            row[parts[-1] + (".php" if path.endswith(".php") else "")] = value
            with self.subTest(path=path), self.assertRaises(ValueError):
                ios.observations(self.out, altered, self.original, self.pins)

    def test_changed_screenshot(self):
        report = self.observations()
        (self.out / "iPad-reload.png").write_bytes((self.out / "iPad-connected.png").read_bytes())
        with self.assertRaises(ValueError):
            ios.observations(self.out, report, self.original, self.pins)


if __name__ == "__main__":
    unittest.main()
