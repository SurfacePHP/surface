"""Exercise candidate evidence validation without a native toolchain or GitHub."""
import json
import os
from pathlib import Path
import plistlib
import re
import runpy
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch
import zipfile

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts"))
import rc_evidence as rc
import rc_installed as installed
import ios_simulator as sim


class Apple(unittest.TestCase):
    def setUp(self):
        self.plugins = ROOT / "plugins"
        self.report = dict(host="macOS-15.8.3-arm64-arm-64bit-Mach-O", status="PASS",
                           source={"directory": str(self.plugins)})

    def mac(self):
        tool = runpy.run_path(str(rc.TESTS / "macos-probes.py"))
        scripts = ["macos-probes.py", "macos-probes.m", "apple_probe_sources.py"]
        report = dict(self.report, level="runtime/ABI", inputs={p: rc.digest(rc.TESTS / p) for p in scripts},
                      compiler="Apple clang version 17.0.0", probeSha256="f" * 64, cases={})
        for slug in tool["PACKAGES"]:
            plugin = slug.replace("-", "_")
            lib = f"/scratch/libsurface_plugin_{plugin}.dylib"
            case = dict(status="PASS", sources=tool["inputs"](self.plugins, slug), librarySha256=rc.sha(lib.encode()),
                        observations={}, commands=[["codesign", "--verify", "--strict", lib]])
            stages = ["abi"]
            if slug == "secure-storage":
                case["testService"] = "dev.surfacephp.probe." + "a" * 32 + ".surface.secure-storage"
                stages.extend(["create", "isolated", "read", "cleanup"])
            for stage in stages:
                case["commands"].append(["/scratch/probe", lib, plugin, stage])
                case["observations"][stage] = "PASS 3 operations, 3 handles, 14 replies freed"
            report["cases"][slug] = case
        return report

    def ios(self):
        tools = runpy.run_path(str(rc.TESTS / "ios-probes.py"))
        device = "01234567-1234-1234-1234-123456789abc"
        report = dict(self.report, level="emulator", packages=list(tools["PACKAGES"]), created=device, deleted=device,
                       xcode="Xcode 16.4", executable="a" * 64, model="model.iPhone-16",
                       runtime="com.apple.CoreSimulator.SimRuntime.iOS-18-5", sdk="18.5",
                       stages={}, commands=[tools["ios_simulator"].SDK_COMMAND], launches={})
        tools["inputs"](self.plugins, report)

        def sim(*args):
            report["commands"].append(["xcrun", "simctl", *args])

        app = tools["APP"]
        sim("list", "runtimes", "-j")
        path = "/scratch/Probe.app"
        binary = path + "/Probe"
        xml, der = "/scratch/probe.plist", "/scratch/probe.der"
        report["build"] = dict(architecture="arm64", platform="IOSSIMULATOR", executable=report["executable"],
                               info=rc.sha(plistlib.dumps(tools["simulator_info"](report["sdk"]))),
                               xml=rc.sha(tools["simulator_entitlements"]()), der="d" * 64)
        report["commands"] += [
            ["/usr/bin/derq", "query", "-f", "xml", "-i", xml, "-o", der, "--raw"],
            ["xcrun", "--sdk", "iphonesimulator", "clang", "-target", "arm64-apple-ios17.0-simulator",
             *tools["entitlement_args"](xml, der), "-o", binary],
            ["codesign", "--force", "--sign", "-", path],
            ["codesign", "--verify", "--strict", path],
            ["xcrun", "lipo", binary, "-verify_arch", "arm64"],
            ["xcrun", "vtool", "-show-build", binary],
        ]
        sim("create", "Surface-Test", report["model"], report["runtime"])
        sim("bootstatus", device, "-b")
        sim("install", device, "/scratch/Probe.app")
        sim("get_app_container", device, app, "app")
        for stage in ("grant", "revoke", "grant-again"):
            sim("privacy", device, "revoke" if stage == "revoke" else "grant", "location", app)
            if stage != "revoke":
                sim("location", device, "set", "52.5200,13.4050")
            sim("launch", device, app, stage)
            report["launches"][stage] = [{"exit": 0, "pid": 1000 + len(report["stages"])}]
            sim("get_app_container", device, app, "data")
            sim("terminate", device, app)
            report["stages"][stage] = "PASS"
        sim("shutdown", device)
        sim("delete", device)
        report["seconds"] = [1] * len(report["commands"])
        return report

    def test_keychain_stages(self):
        report = self.mac()
        self.assertEqual(rc.apple(report, "macos")["abi"], dict(operations=33, handles=33, replies=154))
        del report["cases"]["secure-storage"]["observations"]["cleanup"]
        self.assertRaises(ValueError, rc.apple, report, "macos")

    def test_different_library(self):
        report = self.mac()
        report["cases"]["camera"]["commands"][-1][1] = "/another/camera.dylib"
        self.assertRaises(ValueError, rc.apple, report, "macos")

    def test_incomplete_frees(self):
        report = self.mac()
        report["cases"]["files"]["observations"]["abi"] = "PASS 3 operations, 3 handles, 2 replies freed"
        self.assertRaises(ValueError, rc.apple, report, "macos")

    def test_apple_source(self):
        report = self.mac()
        case = report["cases"]["camera"]
        case["sources"][next(iter(case["sources"]))] = "a" * 64
        self.assertRaises(ValueError, rc.apple, report, "macos")

    def test_simulator(self):
        report = self.ios()
        self.assertEqual(rc.apple(report, "ios")["level"], "emulator/ABI")
        report["deleted"] = "different"
        self.assertRaises(ValueError, rc.apple, report, "ios")

    def test_permission(self):
        report = self.ios()
        cmd = next(c for c in report["commands"] if "revoke" in c)
        cmd[4] = "grant"
        self.assertRaises(ValueError, rc.apple, report, "ios")

    def test_ios_retry_receipt(self):
        report = self.ios()
        attempts = report["launches"]["grant"]
        attempts.insert(0, {"exit": 1, "denied": True})
        self.assertEqual(rc.apple(report, "ios")["launches"]["grant"], attempts)
        attempts[0]["denied"] = False
        self.assertRaises(ValueError, rc.apple, report, "ios")
        del attempts[0]
        attempts[-1]["pid"] = 0
        self.assertRaises(ValueError, rc.apple, report, "ios")

    def test_ios_other_runtime(self):
        report = self.ios()
        report["runtime"] = "com.apple.CoreSimulator.SimRuntime.iOS-18-6"
        self.assertRaises(ValueError, rc.apple, report, "ios")

    def test_simulator_signature(self):
        for token in ("__ents_der", "__entitlements", "IOSSIMULATOR", "xml", "executable", "codesign"):
            report = self.ios()
            if token == "codesign":
                cmd = next(c for c in report["commands"] if "--sign" in c)
                cmd[-1:-1] = ["--entitlements", "/scratch/probe.plist"]
            elif token == "IOSSIMULATOR":
                report["build"]["platform"] = "IOS"
            elif token in report["build"]:
                report["build"][token] = "f" * 64
            else:
                cmd = next(c for c in report["commands"] if token in c)
                cmd.remove(token)
            with self.subTest(token=token), self.assertRaises(ValueError):
                rc.apple(report, "ios")

    def test_source_only(self):
        report = self.ios()
        report["level"] = "analysis"
        self.assertRaises(ValueError, rc.apple, report, "ios")


class Simulator(unittest.TestCase):
    device = "01234567-1234-1234-1234-123456789abc"
    app = "dev.surfacephp.probes"
    rejected = sim.sp.CompletedProcess([], 1, "", "An error was encountered processing the command "
                                       "(domain=FBSOpenApplicationServiceErrorDomain, code=1):\n" + sim.DENIED)

    def test_simulator_build_layout(self):
        tools = runpy.run_path(str(rc.TESTS / "ios-probes.py"))
        group = "SURFACEDEV.dev.surfacephp.probes"
        with tempfile.TemporaryDirectory(prefix="Simulator, test ") as tmp:
            directory = Path(tmp)
            commands = []

            def run(*args):
                cmd = list(map(str, args))
                commands.append(cmd)
                if cmd[0] == "/usr/bin/derq":
                    self.assertEqual(plistlib.loads(Path(cmd[5]).read_bytes()), {
                        "application-identifier": group, "keychain-access-groups": [group]})
                    Path(cmd[7]).write_bytes(b"fixture DER")
                if "--show-sdk-path" in cmd:
                    return "/mock"
                if "clang" in cmd:
                    self.assertEqual(cmd[5], "arm64-apple-ios17.0-simulator")
                    self.assertEqual(cmd[-18:-2:2], ["-Xlinker"] * 8)
                    self.assertEqual(cmd[-17:-2:2], [
                        "-sectcreate", "__TEXT", "__entitlements", tmp + "/probe.plist",
                        "-sectcreate", "__TEXT", "__ents_der", tmp + "/probe.der"])
                    Path(cmd[-1]).write_bytes(tools["simulator_entitlements"]() + b"fixture DER")
                if "vtool" in cmd:
                    return "   platform IOSSIMULATOR\n      minos 17.0"

            with patch.object(tools["platform"], "machine", return_value="arm64"):
                app, info = tools["build"](directory, [], "18.5", run)
            self.assertEqual(info["executable"], rc.digest(app / "Probe"))
            plist = plistlib.loads((app / "Info.plist").read_bytes())
            self.assertEqual(plist["CFBundleSupportedPlatforms"], ["iPhoneSimulator"])
            self.assertEqual(plist["DTSDKName"], "iphonesimulator18.5")
            self.assertEqual([c for c in commands if c[0] == "codesign"], [
                ["codesign", "--force", "--sign", "-", str(app)], ["codesign", "--verify", "--strict", str(app)]])

    def test_diagnostic_categories_only(self):
        data = "dev.surfacephp.probes: Launch failed. RBSRequestErrorDomain: 5 job spawn failed. private child token"
        with patch.object(sim.sp, "run", return_value=sim.sp.CompletedProcess([], 0, data, "")) as run:
            result = sim.diagnose(self.device, self.app)
            self.assertEqual(result, dict(available=True, categories=["launch failed", "job spawn failed"],
                                          errors=["RBSRequestErrorDomain: 5"]))
            self.assertRaises(ValueError, sim.diagnose, "booted", self.app)
            self.assertRaises(ValueError, sim.diagnose, self.device, "unknown")
            run.assert_called_once()
        with patch.object(sim.sp, "run", side_effect=sim.sp.TimeoutExpired("log", 40)):
            self.assertEqual(sim.diagnose(self.device, self.app), {"available": False})

    def test_sdk_selection(self):
        ids = ["com.apple.CoreSimulator.SimRuntime.iOS-" + version for version in ("18-5", "18-6", "26-2", "16-4")]
        self.assertEqual(sim.runtime(reversed(ids), "18.5"), ids[0])
        self.assertEqual(sim.runtime(ids, "26.2.1"), ids[2])
        self.assertEqual(sim.runtime(ids[1:], "18.5"), ids[1])
        self.assertRaises(FileNotFoundError, sim.runtime, ids[2:], "18.5")
        self.assertRaises(ValueError, sim.runtime, ids, "16.4 beta")
        runtimes = [dict(isAvailable=(i != 0), identifier=k, supportedDeviceTypes=[
            dict(name="iPad Pro", identifier="tablet"), dict(name="iPhone 16", identifier="phone"),
        ]) for i, k in enumerate(ids)]
        choose = runpy.run_path(str(rc.TESTS / "ios-probes.py"))["simulator"]
        self.assertEqual(choose(runtimes, "18.5"), ("phone", ids[1]))
        runtimes[0]["isAvailable"] = True
        self.assertEqual(choose(runtimes, "18.5"), ("phone", ids[0]))

    def test_php_simulator_selection(self):
        with tempfile.TemporaryDirectory() as folder:
            xcrun = Path(folder) / "xcrun"
            xcrun.write_text("#!/bin/sh\n"
                             "[ \"$*\" = '--sdk iphonesimulator --show-sdk-version' ] || exit 71\n"
                             "echo 18.5\n")
            xcrun.chmod(0o700)
            env = dict(os.environ, PATH=folder + os.pathsep + os.environ["PATH"])
            data = {f"com.apple.CoreSimulator.SimRuntime.iOS-{v}": [
                dict(name="iPhone 15", udid="disabled", isAvailable=False),
                dict(name="iPhone 16 Pro", udid="phone-" + v, isAvailable=True),
                dict(name="iPad Pro", udid="pad-" + v, isAvailable=True),
            ] for v in ["26-2", "18-6", "18-5"]}
            script = ("require $argv[1]; $list = json_decode(stream_get_contents(STDIN));"
                      "echo simulator($list), ' ', simulator($list, 'iPad');")
            output = subprocess.check_output(["php", "-r", script, str(rc.TESTS / "simulator.php")],
                                             input=json.dumps(data), env=env, text=True)
            self.assertEqual(output, "phone-18-5 pad-18-5")

    def test_early_launch_denial(self):
        ok = sim.sp.CompletedProcess([], 0, self.app + ": 524\n", "")
        attempts = []
        with patch.object(sim.sp, "run", side_effect=[self.rejected, ok]) as run, patch.object(sim.time, "sleep") as delay:
            self.assertEqual(sim.launch(self.device, self.app, "grant", attempts=attempts), 524)
            delay.assert_called_once_with(2)
            self.assertEqual(run.call_args_list[0], run.call_args_list[1])
            self.assertEqual(run.call_args.args[0], ["xcrun", "simctl", "launch", self.device, self.app, "grant"])
        self.assertEqual(attempts, [{"exit": 1, "denied": True}, {"exit": 0, "pid": 524}])

    def test_permanent_denial(self):
        with patch.object(sim.sp, "run", return_value=self.rejected) as run, patch.object(sim.time, "sleep") as wait:
            self.assertRaises(sim.sp.CalledProcessError, sim.launch, self.device, self.app)
            self.assertEqual(run.call_count, 5)
            self.assertEqual(wait.call_count, 4)

    def test_launch_timeout_is_not_a_denial(self):
        with patch.object(sim.sp, "run", side_effect=sim.sp.TimeoutExpired("launch", 300)) as run:
            self.assertRaises(sim.sp.TimeoutExpired, sim.launch, self.device, "dev.surfacephp.smoke")
            run.assert_called_once()
            self.assertEqual(run.call_args.kwargs["timeout"], 300)

    def test_no_retry_for_other_errors_or_started_app(self):
        for rc_, output, message in [(1, "", "Missing application"), (1, "pid", self.rejected.stderr),
                                     (1, "", self.rejected.stderr.replace("code=1", "code=10")),
                                     (0, self.app + ": 0", ""), (0, "another: 543", "")]:
            response = sim.sp.CompletedProcess([], rc_, output, message)
            with patch.object(sim.sp, "run", return_value=response) as run:
                self.assertRaises(sim.sp.CalledProcessError if rc_ else RuntimeError, sim.launch, self.device, self.app)
                run.assert_called_once()
        self.assertRaises(ValueError, sim.launch, "booted", self.app)
        self.assertRaises(ValueError, sim.launch, self.device, "other.app")


class Desktop(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.folder = Path(tmp.name)
        self.sdk = self.folder / "sdk.zip"
        with zipfile.ZipFile(self.sdk, "w") as z:
            z.writestr("surface-core.exe", b"minimal")
            z.writestr("surface-app.exe", b"full")
        self.assets = {"windows/x64/surface_plugin_secure_storage.dll": "a" * 64}
        self.report = dict(status="PASS", level="runtime", host="Windows", sdk=rc.digest(self.sdk).upper(),
                           storage="A" * 64, script=rc.digest(rc.TESTS / "windows-kit.ps1"),
                           fixture=rc.digest(rc.TESTS / "runtime/secure-storage/app.php"), cases=[])
        for name, text in (("counter", "Count: 2"), ("extensions", "SQLite result: 42"), ("device", "Device: windows"),
                           ("create", "Storage result: Created"), ("isolated", "Storage result: Isolated"),
                           ("restart-and-remove", "Storage result: Removed"), ("absent", "Storage result: Isolated")):
            self.report["cases"].append(dict(case=name, status="PASS", expected=text, log="F" * 64,
                                             executable=rc.sha(b"minimal").upper()))

    def test_portable(self):
        self.assertEqual(len(rc.windows_runtime(self.report, self.sdk, self.assets)["cases"]), 7)
        self.report["cases"].pop()
        self.assertRaises(ValueError, rc.windows_runtime, self.report, self.sdk, self.assets)

    def test_runner(self):
        self.report["cases"][0]["executable"] = "b" * 64
        self.assertRaises(ValueError, rc.windows_runtime, self.report, self.sdk, self.assets)

    def test_storage(self):
        self.report["storage"] = "b" * 64
        self.assertRaises(ValueError, rc.windows_runtime, self.report, self.sdk, self.assets)

    def test_abi(self):
        report = dict(system="linux", host="Linux", sdk="1.0.0-rc.2", level="runtime/ABI", cases={},
                      status="PASS", test=rc.digest(rc.TESTS / "desktop-probes.py"), abi=rc.digest(rc.TESTS / "package-abi.py"))
        assets = {}
        for slug in rc.load(ROOT / "scripts/component-versions.json")["plugins"]:
            manifest = ROOT / "plugins" / slug / "composer.json"
            meta = rc.load(manifest)["extra"]["surfacephp"]
            if "plugin" in meta and "linux" in meta.get("desktopPlatforms", ["linux"]):
                filename = "libsurface_plugin_" + meta["plugin"] + ".so"
                value = rc.sha(slug.encode())
                assets["linux/" + filename] = value
                report["cases"][slug] = dict(manifest=rc.digest(manifest), file=filename, sha256=value, status="PASS")
        (self.folder / "abi.json").write_text(json.dumps(report))
        self.assertEqual(len(rc.desktop_abi(self.folder, "linux", assets, report["sdk"])["packages"]), 22)
        assets["linux/libsurface_plugin_device.so"] = "a" * 64
        self.assertRaises(ValueError, rc.desktop_abi, self.folder, "linux", assets, report["sdk"])


class Installed(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.catalog = self.root / "catalog"
        (self.catalog / "packages").mkdir(parents=True)
        self.version = "1.0.0-rc.2"
        self.packages = {}
        for name in ["dev-client", "device", "editor"]:
            manifest = dict(name="surfacephp/" + name, version=self.version)
            if name != "dev-client":
                manifest["extra"] = {"surfacephp": dict(plugin=name) if name == "device" else dict(features=["editor"])}
            path = self.catalog / "packages" / f"{name}-{self.version}.zip"
            with zipfile.ZipFile(path, "w") as z:
                z.writestr("composer.json", json.dumps(manifest))
                z.writestr("README.md", "Test")
            self.packages[name] = dict(version=self.version, sha256=rc.digest(path))
        self.fixture = rc.digest(ROOT / "tests/runtime/package/app.php")
        self.case = dict(status="PASS", versionName=self.version, versionCode=2000102, versionPinned=True,
                         apkSha256="a" * 64, logSha256="b" * 64, exit=0, seconds=5.1, crash=False)

    def test_studio_deb_binds_download_to_zip_and_driver(self):
        files = ["surface", "surface.bin", "app/app.php", "lib/plugins/libsurface_plugin_device.so"]
        with zipfile.ZipFile(self.root / "application.zip", "w") as z:
            for file in files:
                z.writestr("Application/" + file, file)
        report = dict(package="dev.surfacephp.app", version="1.0.0", deb="a"*64,
                      files={name: rc.sha(name.encode()) for name in files},
                      driver=rc.digest(rc.TESTS / "studio-browser.mjs"), test=rc.digest(rc.TESTS / "studio-browser.php"))
        path = self.root / "observations.json"
        path.write_text(json.dumps(report))
        self.assertEqual(installed.studio_deb(self.root), report)
        for change in [dict(files={}), dict(driver="b"*64), dict(deb=""), dict(version="2.0.0")]:
            path.write_text(json.dumps(report | change))
            self.assertRaises(ValueError, installed.studio_deb, self.root)

    def test_mirror_counts(self):
        meta, count = rc.package_inventory(self.catalog, self.packages, self.packages)
        self.assertEqual(count, 6)
        self.assertEqual(meta["dev-client"], {})
        install = dict(packages=sorted(self.packages), fixtureSha256=self.fixture, verifiedFiles=6, features=["editor"])
        rc.check_installation(install, meta, count)
        for field, val in [("verifiedFiles", 5), ("fixtureSha256", "0"*64), ("features", []), ("packages", ["device"])]:
            self.assertRaises(ValueError, rc.check_installation, {**install, field: val}, meta, count)

    def test_wrong_catalog(self):
        for wrong in [dict(version="0.0.0"), dict(sha256="d"*64)]:
            packages = dict(self.packages, device={**self.packages["device"], **wrong})
            self.assertRaises((OSError, ValueError), rc.package_inventory, self.catalog, packages, ["device"])
        self.assertRaises(ValueError, rc.package_inventory, self.catalog, self.packages, ["../device"])

    def test_project_commands(self):
        cli = "/tmp/run/Установка SDK/surface"
        php = ["/tmp/run/Установка SDK/php.bin", "-n"]
        plugins = [*php, "/tmp/run/Установка SDK/plugins.php"]
        root = "/tmp/run/case-123/"
        project = root + "Проект Ω"
        bundle = root + "Standalone bundle"
        selected = ["admob", "device"]
        libraries = {"linux/libsurface_plugin_device.so": "a" * 64}
        tests = {"install": dict(commands=[{}, {"argv": [cli, "--version"]}])}

        def row(target, *args):
            calls = []
            for argv in args:
                calls.append(dict(argv=argv, cwd=project if argv[:2] == [cli, "plugin"] else "/tmp/run",
                                  exit=0, stdoutSha256="e" * 64))
            tests[target + "/combined"] = dict(commands=calls, status="PASS")
            return calls

        features = [*plugins, "features", project]
        add = row("composer", [cli, "new", project], [cli, "plugin", "add", *selected], features)
        remove = row("remove", [cli, "plugin", "remove", *selected], features, [*plugins, "discover", project])
        linux = row("linux", [cli, "check", project], [cli, "build", project, bundle], [bundle + "/surface", "--check"],
                    ["/bin/python3", "/src/tests/package-abi.py", bundle + "/lib/plugins/libsurface_plugin_device.so", "device"])
        for os_name, tool in [("android", [*plugins, "discover"]), ("ios", [*php, "/tmp/run/Установка SDK/mobile.php", "ios-link"])]:
            cmd = [cli, "check", project, "--platform", os_name]
            calls = row(os_name, cmd, cmd, [*tool, project])
            calls[0].update(exit=1, expectedError="Missing or invalid SURFACE_ADMOB_APP_ID")

        def verify():
            installed.project_commands(tests, "combined", selected, libraries)
            for name in tests.keys() - {"install"}:
                rc.checked_commands(tests[name])

        verify()
        for cmd, bad in [(add[1], dict(cwd="/tmp/run")), (add[1], dict(argv=[cli, "plugin", "add", "device"])),
                         (remove[0], dict(argv=add[1]["argv"])), (linux[2], dict(argv=[cli, "check", project])),
                         (linux[3], dict(argv=[*linux[3]["argv"][:-1], "camera"])), (linux[3], dict(cwd="/elsewhere")),
                         (calls[0], dict(exit=0)), (calls[0], dict(expectedError="Unknown plugin"))]:
            with patch.dict(cmd, bad):
                self.assertRaises(ValueError, verify)
        for target in ("android", "ios", "linux"):
            case = tests[target + "/combined"]
            with patch.dict(case, commands=case["commands"][1:]):
                self.assertRaises(ValueError, verify)

    def test_go_installation(self):
        pins = rc.load(ROOT / "scripts/component-versions.json")
        packages = {}
        for slug, version in {**pins["plugins"], "dev-client": pins["dev-client"]}.items():
            path = self.catalog / "packages" / f"{slug}-{version}.zip"
            with zipfile.ZipFile(path, "w") as z:
                z.writestr("composer.json", json.dumps(dict(name="surfacephp/" + slug, version=version,
                                                           extra={"surfacephp": {}})))
            packages[slug] = dict(version=version, sha256=rc.digest(path))
        sources = {name: rc.digest(ROOT / "apps/surface-go" / name)
                   for name in ["app.php", "Servers.php", "tests/launcher.php"]}
        go = dict(goSources=sources, inputs={"/tmp/Go/tests/launcher.php": sources["tests/launcher.php"]},
                  installation=dict(packages=sorted(packages.keys() - {"dev-client", "admob"}), features=[],
                                    fixtureSha256=self.fixture, verifiedFiles=33))
        args = go, packages, pins["sdk"], self.catalog
        self.assertEqual(len(rc.go_launch(*args)), 33)
        with patch.dict(sources, {"Servers.php": "f" * 64}):
            self.assertRaises(ValueError, rc.go_launch, *args)
        with patch.dict(go["installation"], packages=sorted(packages.keys() - {"device", "dev-client"})):
            self.assertRaises(ValueError, rc.go_launch, *args)
        with patch.dict(packages["device"], version="0.0.0"):
            self.assertRaises(ValueError, rc.go_launch, *args)

    def test_emulator_logs_and_manifest(self):
        folder, apps, sdk = self.root / "observations", self.root / "candidate/android", self.root / "sdk.zip"
        apps.mkdir(parents=True)
        with zipfile.ZipFile(sdk, "w") as z:
            z.writestr("sdk-version", self.version)
            z.writestr("surface", "cli")
            z.writestr("preview-server.php", "server")
        builds = {k: dict(apkSha256=rc.sha(k.encode()), versionCode=2000102, versionName=self.version)
                  for k in ("device", "go", "custom", "dev")}
        (apps / "results.json").write_text(json.dumps(builds))
        machine = dict(host="Linux-test", device="sdk_gphone64_x86_64")

        def case(client, name, *lines):
            path = folder / name / "test.log"
            path.parent.mkdir(parents=True)
            path.write_text("\n".join(lines) + "\n")
            return {**self.case, **builds[client], "logSha256": rc.digest(path)}

        device = case("device", "device/device", "Android native Device plugin test passed")
        device.update(testSha256=rc.digest(rc.TESTS / "android-device.php"), command=[
            "php", "/src/tests/android-device.php", "--serial", "emulator-5560", "--port", "5038", "--apk", str(apps / "device.apk")])
        (folder / "device/results.json").write_text(json.dumps(dict(machine, cases={"device": device}, providerSha256=None)))
        report = dict(machine, sdk=self.version, sdkSha256=rc.sha(b"cli"), serverSha256=rc.sha(b"server"),
                      manifestSha256=rc.digest(apps / "results.json"), testSha256=rc.digest(rc.TESTS / "android-pairing.php"),
                      projectSha256=rc.digest(rc.TESTS / "runtime/pairing/app.php"), cases={})
        for client in ("go", "dev", "custom"):
            for kind in ("manual", "qr", "protocol"):
                name = client + "-" + kind
                lines = ["Incompatible server version diagnosed"] if kind == "protocol" else [
                    "Pairing, installed and missing plugin responses, interaction passed",
                    "Reload, transport interruption and worker restart retained state; Home restored"]
                report["cases"][name] = case(client, "pairing/" + name, *lines)

        def verify():
            (folder / "pairing/results.json").write_text(json.dumps(report))
            return installed.emulator(folder, apps, builds, sdk, live=True)

        self.assertEqual(len(verify()["pairing"]), 9)
        for key in ("manifestSha256", "projectSha256", "sdkSha256", "serverSha256", "device"):
            with patch.dict(report, {key: "a" * 64}):
                self.assertRaises(ValueError, verify)
        with patch.dict(report["cases"]["custom-manual"], apkSha256=builds["go"]["apkSha256"]):
            self.assertRaises(ValueError, verify)
        path = folder / "pairing/go-qr/test.log"
        path.write_text("Pairing, installed and missing plugin responses, interaction passed\n")
        self.assertRaises(ValueError, verify)
        report["cases"]["go-qr"]["logSha256"] = rc.digest(path)
        self.assertRaises(ValueError, verify)

    def test_cli_evidence(self):
        tests = {"install": {"commands": [{}, {"argv": ["/sdk/surface", "--version"]}]}}
        (self.root / "profiles").mkdir()
        guards = ("sdk: sync", "sdk: remove clipboard", "sdk: add files", "sdk: update", "sdk: update --dry-run",
                  "package: add device", "package: add surfacephp/device", "lock: sync", "lock: add device",
                  "lock: remove clipboard")
        for name, script, marker in [
            ("cli", "cli.sh", "CLI smoke tests passed"),
            ("cli-packages", "local-plugins.php",
             "Offline catalog, Composer versions, edit protection, state migration, removal and recovery passed"),
            ("cli-versions", "local-version-guard.php", "\n".join("PASS " + case for case in guards)),
            ("cli-runtime", "linux-runtime.py", "Verified ELF dependencies, stripping and Web marker. Packed relocations:"),
        ]:
            log = f"profiles/{name}.log"
            (self.root / log).write_text(marker + "\n")
            argv = ["bash", "/src/tests/loopback-only.sh", {"sh": "bash", "py": "/usr/bin/python3",
                    "php": "php"}[script.split(".")[-1]], "/src/tests/" + script, "/sdk/surface"]
            command = dict(log=log, argv=argv, exit=0, stdoutSha256=rc.digest(self.root / log))
            inputs = {p: rc.digest(rc.TESTS / Path(p).name) for p in (argv[1], argv[3])}
            tests["profile/" + name] = dict(status="PASS", level="runtime", commands=[command], inputs=inputs)
        report = dict(tests=tests)
        self.assertEqual(len(rc.cli(report, logs=self.root)), 4)
        cmd = tests["profile/cli-versions"]["commands"][0]
        with patch.dict(cmd, argv=[*cmd["argv"][:-1], "/old-sdk/surface"]):
            self.assertRaises(ValueError, rc.cli, report)
        with patch.dict(cmd, argv=[*cmd["argv"][:2], "echo", *cmd["argv"][3:]]):
            self.assertRaises(ValueError, rc.cli, report)
        path = self.root / cmd["log"]
        markers = path.read_text()
        path.write_text("Loading composer repositories with package information\nGenerating autoload files\n" + markers)
        cmd["stdoutSha256"] = rc.digest(path)
        self.assertEqual(len(rc.cli(report, logs=self.root)), 4)
        for prefix in ("PASS sdk: sync\n", "FAIL sdk: sync (exit 0)\n"):
            path.write_text(prefix + markers)
            cmd["stdoutSha256"] = rc.digest(path)
            self.assertRaises(ValueError, rc.cli, report, logs=self.root)
        path.write_text("PASS sdk: sync\n")
        self.assertRaises(ValueError, rc.cli, report, logs=self.root)
        cmd["stdoutSha256"] = rc.digest(path)
        self.assertRaises(ValueError, rc.cli, report, logs=self.root)

    def test_jvm_evidence(self):
        callbacks = runpy.run_path(str(rc.TESTS / "android-callbacks.py"))
        cli = "/tmp/sdk/surface"
        tests = {"install": {"commands": [{}, {"argv": [cli, "--version"]}]}}
        (self.root / "profiles").mkdir()
        for name, slugs, script, test in [
            ("jvm-plugins", sorted(callbacks["PACKAGES"]), "android-callbacks.py", "AndroidCallbacks.java"),
            ("jvm-admob", ["admob"], "admob-callbacks.py", "AdMobCallbacks.java"),
        ]:
            sources = [rc.TESTS / test, rc.TESTS / script, ROOT / "platform/android/SurfacePlugin.java"]
            for slug in slugs:
                sources.extend((ROOT / "plugins" / slug / "android").rglob("*.java"))
                path = self.catalog / "packages" / f"{slug}-{self.version}.zip"
                with zipfile.ZipFile(path, "w") as z:
                    value = dict(name="surfacephp/" + slug, version=self.version, extra={"surfacephp": {}})
                    z.writestr("composer.json", json.dumps(value))
                self.packages[slug] = dict(version=self.version, sha256=rc.digest(path))
            log = "profiles/" + name + ".log"
            lines = [p.name + " " + rc.digest(p) for p in sources]
            details = dict(calls=34, completions=34)
            if name == "jvm-plugins":
                cases = re.findall(r'^\s*scenario\("([^"]+)"', (rc.TESTS / test).read_text(), re.M)
                lines.extend([callbacks["JSON_SHA"], callbacks["ZXING_SHA"], *("PASS " + c for c in cases),
                              "412 calls, 412 completions, 0 failed scenarios"])
                details = dict(androidJsonSha256=callbacks["JSON_SHA"], zxingSha256=callbacks["ZXING_SHA"],
                               calls=412, completions=412, scenarios=len(cases))
            else:
                lines.append("34 AdMob operations, exactly one completion each, no pending deadlines")
            (self.root / log).write_text("\n".join(lines) + "\n")
            project = "/tmp/" + name
            args = (["/tmp/android-json.jar", "--sdk", "/android", "--zxing", "/tmp/sdk/android/zxing-core-3.5.3.jar"]
                    if name == "jvm-plugins" else [])
            argv = ["bash", str(rc.TESTS / "loopback-only.sh"), "/bin/python3", str(rc.TESTS / script), *args,
                    "--source", project + "/vendor/surfacephp"]
            command = dict(log=log, cwd=str(ROOT), exit=0, argv=argv, stdoutSha256=rc.digest(self.root / log))
            calls = [dict(cwd=cwd, exit=0, argv=cmd, stdoutSha256="f"*64) for cwd, cmd in [
                ("/tmp", [cli, "new", project]), (project, [cli, "plugin", "add", *slugs]),
                ("/tmp", ["/tmp/sdk/php.bin", "-n", "/tmp/sdk/plugins.php", "features", project]),
            ]]
            install = dict(packages=slugs, fixtureSha256=self.fixture, verifiedFiles=len(slugs), features=[])
            tests["profile/" + name] = dict(status="PASS", level="unit/mock", packages=slugs, installation=install,
                                             commands=[*calls, command], inputs={p: rc.digest(Path(p)) for p in (argv[1], argv[3])},
                                             **details)
        index = self.catalog / "catalog.json"
        index.write_text(json.dumps({"packages": {"surfacephp/" + k: v for k, v in self.packages.items()}}))
        report = dict(tests=tests, catalogs=[dict(sha256=rc.digest(index))])
        self.assertEqual(len(rc.jvm(report, self.catalog, logs=self.root)), 2)
        for call, index in ((command, -1), (command, 3), (calls[1], -1), (calls[2], 2),
                            (tests["profile/jvm-plugins"]["commands"][-1], 8)):
            wrong = call["argv"].copy()
            wrong[index] = "/different"
            with patch.dict(call, argv=wrong):
                self.assertRaises(ValueError, rc.jvm, report, self.catalog, logs=self.root)
        for key, value in [("calls", 413), ("androidJsonSha256", "0" * 64), ("scenarios", 1), ("level", "emulator")]:
            with patch.dict(tests["profile/jvm-plugins"], {key: value}):
                self.assertRaises(ValueError, rc.jvm, report, self.catalog, logs=self.root)
        (self.root / log).write_text(lines[-1])
        command["stdoutSha256"] = rc.digest(self.root / log)
        self.assertRaises(ValueError, rc.jvm, report, self.catalog, logs=self.root)

    def test_device_receipt(self):
        installed.installed_case(self.case, self.case)
        for key, wrong in [("crash", True), ("exit", 1), ("apkSha256", "c"*64), ("versionPinned", False),
                           ("versionName", "1.0.0-rc.1"), ("versionCode", 2000101), ("status", "FAIL"),
                           ("logSha256", ""), ("seconds", 0)]:
            self.assertRaises(ValueError, installed.installed_case, {**self.case, key: wrong}, self.case)

    def test_report_binding(self):
        child = {"argv": ["sh", "test.sh"], "exit": 0, "stdoutSha256": "f"*64}
        row = dict(status="PASS", commands=[child])
        report = dict(tests={"install": row}, counts={"PASS": 1})
        installed.verify_results(report, ["install"])
        self.assertRaises(ValueError, installed.verify_results, report, ["install", "profile/cli"])
        for key, value in [("exit", -15), ("interrupted", True), ("stdoutSha256", "bad"), ("argv", [])]:
            row["commands"] = [{**child, key: value}]
            self.assertRaises(ValueError, installed.verify_results, report, ["install"])
        row["commands"] = [{**child, "exit": 1, "expectedError": "Install failed"}]
        self.assertRaises(ValueError, installed.verify_results, report, ["install"])

    def test_idle_receipt(self):
        sdk = self.root / "linux.zip"
        app = (ROOT / "src/App.php").read_bytes()
        token = b"public static function tick(): ?string\n    {"
        self.assertEqual(app.count(token), 1)
        modified = app.replace(token, token + b"\n        file_put_contents(getenv('TICK_TRACE'), hrtime(true) . "
                               b"PHP_EOL, FILE_APPEND);")
        with zipfile.ZipFile(sdk, "w") as z:
            z.writestr("sdk/src/App.php", app)
            z.writestr("surface-core.bin", "bin")
        case = dict(appClass=rc.sha(app), instrumented=rc.sha(modified), runtime=rc.sha(b"bin"),
                    ticks=12, idleWindows=5, chains=2,
                    renderer=dict(renderer="cairo", disabled="gl,vulkan", software=False, sapi="embed"))
        installed.idle(case, sdk)
        for key, value in [("ticks", 11), ("idleWindows", 4), ("chains", 0), ("renderer", {}),
                           ("runtime", "c"*64), ("instrumented", rc.sha(app))]:
            self.assertRaises(ValueError, installed.idle, {**case, key: value}, sdk)

    def test_different_studio_binary(self):
        sdk = self.root / "linux.zip"
        demo = self.root / "demo.zip"
        assets = {"linux/libsurface_plugin_device.so": rc.sha(b"library")}
        contents = {"lib/libphp.so": "php", "sdk/src/App.php": "app"}
        with zipfile.ZipFile(sdk, "w") as z:
            z.writestr("surface-core.bin", "bin")
            z.writestr("app-launcher.sh", "exec")
            z.writestr("sdk-version", self.version)
            for path, data in contents.items():
                z.writestr(path, data)

        def write(binary):
            with zipfile.ZipFile(demo, "w") as z:
                launcher = zipfile.ZipInfo("Application/surface")
                launcher.external_attr = 0o100755 << 16
                z.writestr(launcher, "exec")
                z.writestr("Application/surface.bin", binary)
                z.writestr("Application/lib/plugins/libsurface_plugin_device.so", "library")
                z.writestr("Application/app/app.php", "Updated linux")
                z.writestr("Application/app/composer.json", json.dumps({"provide": {"surfacephp/surface": self.version}}))
                z.writestr("Application/app/vendor/composer/installed.json", json.dumps({
                    "packages": [dict(name="surfacephp/device", version=self.version)]}))
                for path, data in contents.items():
                    z.writestr("Application/" + path, data)
        write("bin")
        self.assertEqual(installed.studio(demo, sdk, assets, self.packages), rc.digest(demo))
        write("other bin")
        self.assertRaises(ValueError, installed.studio, demo, sdk, assets, self.packages)


if __name__ == "__main__":
    unittest.main()
