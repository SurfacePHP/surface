#!/usr/bin/env python3
"""Small, offline regression checks for the acceptance driver itself."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import runpy
import shutil
import struct
import subprocess as sp
import sys
import tempfile
import unittest
from unittest.mock import patch
import zipfile

from acceptance import Acceptance, Blocked, NotApplicable, asset_hashes, project_groups, verify_kit_versions
from acceptance_profiles import Profiles, jvm_counts
from android_build import (RUNTIME_LIBRARIES, settings, template_runtime, verify_badging,
                           verify_dex, verify_installed, verify_runtime, version_code)


class Runner(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory(prefix="acceptance-selftest-")
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.out = self.root / "report"
        self.out.mkdir()
        self.args = argparse.Namespace(report=self.out, platform=["linux"], profile=["plugins"], fixtures=None,
                                       package=["nfc"], release=self.root, check_only=False, objc_prefix=None)
        self.session = Acceptance(self.args, self.root)
        self.session.selected = list(self.args.package)
        self.session.catalog = {"surfacephp/nfc": (self.root / "catalog", {})}

    def report(self):
        return json.loads((self.out / "results.json").read_bytes())

    def test_xvfb_web_compositing_is_scoped_to_windows(self):
        profiles = Profiles(self.session, Blocked, NotApplicable)
        profiles.env["SURFACE_TEST_XVFB"] = "/usr/bin/Xvfb"
        with patch.object(profiles, "fixtures", return_value=self.root), patch.object(profiles, "command") as command:
            profiles.linux("web")
            profiles.linux("frameworks")
            calls = {call.args[0]: call.kwargs for call in command.call_args_list}
        self.assertEqual(set(calls), {"web", "hybrid", "web-plugins", "frameworks-http", "frameworks-ui"})
        for name, env in calls.items():
            window = name in {"web", "hybrid", "frameworks-ui"}
            self.assertEqual(env.get("WEBKIT_DISABLE_DMABUF_RENDERER"), "1" if window else None)
            self.assertEqual(env.get("GSK_RENDERER"), "cairo" if window else None)
        del profiles.env["SURFACE_TEST_XVFB"]
        with patch.object(profiles, "test") as test:
            profiles.linux("web")
            for call in test.call_args_list:
                self.assertNotIn("WEBKIT_DISABLE_DMABUF_RENDERER", call.kwargs)
                self.assertNotIn("GSK_RENDERER", call.kwargs)

    def test_android_features_and_actions_use_separate_emulators(self):
        self.args.keep_apks = False
        profiles = Profiles(self.session, Blocked, NotApplicable)
        profiles.public = {"editor", "clipboard"}
        apps = profiles.work / "android-plugins"
        provider = profiles.work / "android-plugins-provider.apk"

        def prepare(name, *args, **options):
            if name == "android-plugins-provider":
                args[-1].touch()
            if name == "android-plugins-build":
                apps.mkdir()
                (apps / "results.json").write_text("{}")

        with patch.object(profiles, "command", side_effect=prepare) as command:
            profiles.native_apps("plugins")
        runs = [c for c in command.call_args_list if "--case" in c.args]
        self.assertEqual(len(runs), 2)
        for call, case in zip(runs, ("features", "actions")):
            self.assertEqual(call.args[call.args.index("--case"):], ("--case", case))
            self.assertEqual(call.kwargs["SURFACE_ANDROID_SMALL_DISPLAY"], "1")
            self.assertEqual(call.kwargs["SURFACE_ANDROID_TEST_WORK"], str(self.root / f"avd-android-plugins-{case}"))
            self.assertEqual(call.args[call.args.index("--provider") + 1], provider)

    def test_wine_release_assets(self):
        assets = runpy.run_path(str(Path(__file__).with_name("windows-wine.py")))["release_assets"]
        sdk = self.root / "Installed SDK"
        sdk.mkdir()
        manifest = sdk / "plugin-assets.json"
        pins = {}
        for i in range(22):
            name = f"windows/x64/surface_plugin_example_{i}.dll"
            file = self.root / name.replace("/", "-")
            file.write_bytes(f"library {i}".encode())
            pins[name] = hashlib.sha256(file.read_bytes()).hexdigest()
        manifest.write_text(json.dumps(pins))
        self.assertEqual({name: sha for name, (_, sha) in assets(sdk, self.root).items()},
                         {Path(p).name: sha for p, sha in pins.items()})
        extra = self.root / "windows-x64-surface_plugin_unknown.dll"
        extra.write_text("unexpected")
        with self.assertRaises(ValueError):
            assets(sdk, self.root)
        extra.unlink()
        file.write_bytes(b"changed")
        with self.assertRaises(ValueError):
            assets(sdk, self.root)
        file.unlink()
        target = self.root / "not-a-companion"
        target.write_bytes(b"library 21")
        file.symlink_to(target)
        with self.assertRaises(ValueError):
            assets(sdk, self.root)
        pins.pop(name)
        manifest.write_text(json.dumps(pins))
        with self.assertRaises(ValueError):
            assets(sdk, self.root)
        manifest.write_text(json.dumps({**pins, "../other.dll": "a" * 64}))
        with self.assertRaises(ValueError):
            assets(sdk, self.root)

    def test_one_emulator_preserves_both_results(self):
        code = runpy.run_path(str(Path(__file__).with_name("android-pairing.py")))
        suite = code["installed_suite"]
        args = argparse.Namespace(apps=self.root / "apps", device_report=self.out / "device")
        for standalone, pairing in ((0, 0), (1, 0), (0, 1), (-15, 1)):
            order = []
            def probe(cmd):
                order.append("device")
                self.assertEqual(cmd[2:], [args.apps, args.device_report, "--case", "device"])
                return sp.CompletedProcess(cmd, standalone)
            with patch.object(sp, "run", probe), patch.dict(suite.__globals__, devices=lambda _: order.append("pair") or pairing):
                self.assertEqual(suite(args), int(bool(standalone or pairing)))
                self.assertEqual(order, ["device", "pair"])
        args.device_report = None
        with patch.object(sp, "run", side_effect=AssertionError), patch.dict(suite.__globals__, devices=lambda _: 0):
            self.assertEqual(suite(args), 0)

    def test_release_instructions(self):
        source = Path(__file__).resolve()
        files = source.parents[1]
        examples = runpy.run_path(str(source.with_name("kit-instructions.py")))["examples"]
        start, update, demo, quick, cli, apple = examples(
            files / "scripts/local-kit/START-HERE.md", files / "docs/migration-1.0.md")
        self.assertIn("install-only", start)
        self.assertIn("update --rollback", update)
        self.assertIn("device-linux-x64.zip", demo)
        self.assertEqual(len(quick.splitlines()), 4)
        self.assertIn("install-linux-x64.txt", cli)
        self.assertEqual(apple.count("--report"), 2)

    def test_kit_pins(self):
        folder = self.root / "catalog"
        folder.mkdir()
        studio = self.session.sdk / "studio"
        studio.mkdir(parents=True)
        versions = {"surfacephp/nfc": "1.0.1", "surfacephp/dev-client": "1.0.0-rc.2"}
        catalog = {"sdk": "1.1.0", "packages": {name: {"version": v} for name, v in versions.items()}}
        data = json.dumps(catalog).encode()
        (folder / "catalog.json").write_bytes(data)
        (studio / "studio-version").write_text("1.1.0\n")
        (studio / "studio-revision").write_text("a" * 40)
        manifest = self.root / "versions.json"
        pins = {"sdk": "1.1.0", "studio": "1.1.0", "studioBase": "a" * 40, "dev-client": "1.0.0-rc.2",
                "plugins": {"nfc": "1.0.1"}, "catalogSha256": hashlib.sha256(data).hexdigest(),
                "platforms": {"linux-x64": {"url": "surface-sdk-linux-x64.zip", "sha256": "b" * 64}}}

        def check(supplemental=False):
            manifest.write_text(json.dumps(pins))
            return verify_kit_versions(folder, catalog, self.session.sdk, "b" * 64, supplemental=supplemental)

        self.assertEqual(check()["studioVersion"], "1.1.0")
        pins["studio"] = "1.0.2"
        with self.assertRaisesRegex(RuntimeError, "Studio"):
            check()
        (studio / "component-version").write_text("1.0.2")
        self.assertEqual(check()["studioVersion"], "1.0.2")
        pins["plugins"]["nfc"] = pins["sdk"]
        with self.assertRaisesRegex(RuntimeError, "package versions"):
            check()
        pins["packages"] = versions
        self.assertIn("versionsSha256", check(True))
        pins["packages"].pop("surfacephp/nfc")
        with self.assertRaisesRegex(RuntimeError, "package versions"):
            check(True)
        (folder / "catalog.json").write_bytes(data + b"\n")
        with self.assertRaisesRegex(RuntimeError, "catalog disagree"):
            check(True)

    def test_android_versions(self):
        for version, code in [("1.0.0-beta.99", 2000099), ("1.0.0-rc.1", 2000101),
                              ("1.0.0-rc.2", 2000102), ("1.0.0", 2000200), ("1.0.1-beta.1", 2000201),
                              ("999.99.99", 2000000000)]:
            env = dict(settings(version), SURFACE_ANDROID_APP_ID="dev.surfacephp.fixture")
            self.assertEqual(env["SURFACE_ANDROID_VERSION_CODE"], str(code))
            info = f"package: name='dev.surfacephp.fixture' versionCode='{code}' versionName='{version}'"
            self.assertEqual(verify_badging(info, env), {"versionName": version, "versionCode": code})
            for wrong in [info.replace(str(code), "42"), info.replace(version, "0.1.0"), info.replace("fixture", "other")]:
                with self.assertRaises(ValueError):
                    verify_badging(wrong + "\n" + info, env)
        for version in ["1.0.0-rc.0", "1.0.0-rc.100", "1.0.0-dev", "1.00.0", "1000.0.0", "1.2.3-rc.1０"]:
            with self.assertRaises(ValueError):
                version_code(version)

    def test_installed_android_versions(self):
        build = {"id": "dev.surfacephp.go", "versionName": "1.0.0-rc.2", "versionCode": 2000102}
        info = ("Packages:\n  Package [dev.surfacephp.go] (abc):\n"
                "    versionCode=2000102 minSdk=33 targetSdk=36\n    versionName=1.0.0-rc.2\n")
        self.assertEqual(verify_installed(info, build),
                         {"versionName": "1.0.0-rc.2", "versionCode": 2000102, "versionPinned": True})
        self.assertFalse(verify_installed(info, {"id": build["id"]})["versionPinned"])
        for wrong in (info.replace(".go]", ".other]"), info.replace("rc.2", "rc.1"),
                      info.replace("2000102", "2000101"), info + info, ""):
            with self.assertRaises(ValueError):
                verify_installed(wrong, build)
        with self.assertRaises(ValueError):
            verify_installed(info, {"id": build["id"], "versionName": build["versionName"]})

    def test_android_apk_receipts(self):
        build_for = runpy.run_path(str(Path(__file__).with_name("android-installed.py")))["build_for"]
        apk, receipt = self.root / "demo.apk", self.root / "results.json"
        apk.write_bytes(b"fixture")
        digest = hashlib.sha256(apk.read_bytes()).hexdigest()
        package = "dev.surfacephp.demo"
        version = {"versionName": "1.0.0-rc.2", "versionCode": 2000102}
        row = {"id": package, "apkSha256": digest, "status": "PASS", **version}
        single = {"app": package, "android": digest, "name": "demo", **version}
        for data in ({"demo": row}, {"cases": {"demo": row}}, single):
            receipt.write_text(json.dumps(data))
            self.assertEqual(build_for(apk, package)["apkSha256"], digest)
            with self.assertRaises(ValueError):
                build_for(apk, "dev.surfacephp.other")
        for data in ({"demo": dict(row, status="FAIL")}, {"demo": dict(row, versionCode=None)},
                     {"demo": dict(row, apkSha256="0" * 64)}, dict(single, name="other")):
            receipt.write_text(json.dumps(data))
            with self.assertRaises(ValueError):
                build_for(apk, package)

    def test_android_runtime_reuse(self):
        archive, index = self.root / "runtime.zip", self.root / "runtime.json"
        apk = self.root / "aligned.apk"
        libs = {name: name.encode() * 1000 for name in RUNTIME_LIBRARIES}

        def pack(file, method=zipfile.ZIP_DEFLATED):
            with zipfile.ZipFile(file, "w", compression=method) as z:
                if file == apk:
                    z.writestr("assets/demo", b"test")
                for name, content in libs.items():
                    z.writestr(name, content)

        pack(archive)
        with self.assertRaisesRegex(ValueError, "Incomplete"):
            template_runtime(self.root)
        index.write_text(json.dumps({"sha256": hashlib.sha256(archive.read_bytes()).hexdigest(),
                                     "libraries": {k: hashlib.sha256(v).hexdigest() for k, v in libs.items()}}))
        expected = template_runtime(self.root)
        pack(apk)
        self.assertEqual(len(verify_runtime(apk, expected)), 64)
        pack(apk, zipfile.ZIP_STORED)
        with self.assertRaisesRegex(ValueError, "differs"):
            verify_runtime(apk, expected)
        libs.pop(RUNTIME_LIBRARIES[0])
        pack(apk)
        with self.assertRaisesRegex(ValueError, "Incomplete"):
            verify_runtime(apk, expected)
        archive.write_bytes(b"corrupt")
        with self.assertRaisesRegex(ValueError, "Changed"):
            template_runtime(self.root)
        archive.unlink()
        index.unlink()
        for name in RUNTIME_LIBRARIES:
            file = self.root / name
            file.parent.mkdir(exist_ok=True, parents=True)
            file.write_bytes(b"legacy")
        self.assertEqual(template_runtime(self.root), {})
        self.assertIsNone(verify_runtime(apk, {}))

    def test_android_class_definitions(self):
        # Minimal string/type/class tables. Each DEX refers to all three
        # classes, but only the indices in class_defs are definitions.
        names = ["dev.surfacephp.app.SurfacePlugin", "dev.surfacephp.app.SurfacePlugin$WindowProtection",
                 "example.Plugin"]

        def dex(definitions):
            data = bytearray(136 + 32 * len(definitions))
            data[:8] = b"dex\n039\0"
            struct.pack_into("<II", data, 36, 112, 0x12345678)
            struct.pack_into("<4I", data, 56, 3, 112, 3, 124)
            struct.pack_into("<2I", data, 96, len(definitions), 136)
            for index, name in enumerate(names):
                descriptor = ("L" + name.replace(".", "/") + ";").encode()
                struct.pack_into("<I", data, 112 + 4 * index, len(data))
                struct.pack_into("<I", data, 124 + 4 * index, index)
                data.extend(bytes([len(descriptor)]) + descriptor + b"\0")
            for index, kind in enumerate(definitions):
                struct.pack_into("<I", data, 136 + 32 * index, kind)
            struct.pack_into("<I", data, 32, len(data))
            return data

        def check(second):
            file = self.root / "classes.apk"
            with zipfile.ZipFile(file, "w") as z:
                z.writestr("classes.dex", dex([0, 1]))
                z.writestr("classes2.dex", second)
            with zipfile.ZipFile(file) as z:
                return verify_dex(z, [names[2]])

        self.assertEqual(check(dex([2])), 2)
        for classes in ([1], [0, 2], [2, 2], [4]):
            with self.assertRaises(ValueError):
                check(dex(classes))
        with self.assertRaises(ValueError):
            check(dex([2])[:-1])

    def test_statuses(self):
        def stop(error):
            raise error
        for status, error in (("N/A", NotApplicable()), ("BLOCKED", Blocked()), ("FAIL", RuntimeError("fixture"))):
            self.assertFalse(self.session.case(status, "unit/mock", "negative fixture", lambda: stop(error)))
            self.assertEqual(self.report()["tests"][status]["status"], status)
        self.assertEqual(self.report()["counts"], {"N/A": 1, "BLOCKED": 1, "FAIL": 1})

    def test_unsupported_profile(self):
        Profiles(self.session, Blocked, NotApplicable).execute()
        self.assertEqual(self.report()["counts"], {"N/A": 1})
        self.assertEqual(self.report()["tests"]["profile/linux-nfc"]["packages"], ["nfc"])

    def test_no_cases(self):
        self.session.selected.clear()
        Profiles(self.session, Blocked, NotApplicable).execute()
        self.assertEqual(self.report()["counts"], {"BLOCKED": 1})

    def test_failed_command(self):
        log = self.out / "case.log"
        def run():
            self.session.run(sys.executable, "-c", "print('diagnostic'); raise SystemExit(7)", log=log)
        self.assertFalse(self.session.case("probe", "unit/mock", "failed command", run))
        row = self.report()["tests"]["probe"]
        self.assertEqual(row["status"], "FAIL")
        self.assertEqual(row["commands"][0]["exit"], 7)
        self.assertEqual(row["commands"][0]["stdoutSha256"], hashlib.sha256(log.read_bytes()).hexdigest())
        self.assertIn("diagnostic", row["reason"])
        self.assertFalse(self.session.case("again", "unit/mock", "refuse log reuse", run))
        self.assertEqual(log.read_text(), "diagnostic\n")

    def test_interruption(self):
        log = self.out / "interrupted.log"
        command = """
import json, os, pathlib, signal, subprocess, sys
log = pathlib.Path(sys.argv[1])
print("starting probe", flush=True)
print("live" if log.exists() and "starting probe" in log.read_text() else "buffered", flush=True)
report = log.with_name("results.json")
if report.exists(): print("state", json.loads(report.read_text())["tests"]["timeout"]["status"], flush=True)
child = subprocess.Popen([sys.executable, "-c", "import signal; signal.pause()"])
def stop(*_):
    print("child exited", child.wait(timeout=2), flush=True)
    sys.exit(73)
signal.signal(signal.SIGTERM, stop)
signal.pause()
"""
        def run():
            self.session.run(sys.executable, "-c", command, log, log=log, timeout=1)
        self.assertFalse(self.session.case("timeout", "unit/mock", "interrupt child group", run))
        row = self.report()["tests"]["timeout"]
        self.assertEqual(row["status"], "FAIL")
        cmd = row["commands"][0]
        self.assertTrue(cmd["interrupted"])
        self.assertTrue(log.is_file(), "Output lost after timeout")
        self.assertEqual(log.read_text(), "starting probe\nlive\nstate NOT_RUN\nchild exited -15\n")
        self.assertEqual(cmd["stdoutSha256"], hashlib.sha256(log.read_bytes()).hexdigest())
        self.assertEqual(cmd["exit"], 73)
        self.assertEqual(cmd["log"], log.name)

    def test_interruption_without_log(self):
        def run():
            self.session.run(sys.executable, "-c", "import signal; print('queued', flush=True); signal.pause()", timeout=1)
        self.assertFalse(self.session.case("pause", "unit/mock", "timeout without an explicit log", run))
        cmd = self.report()["tests"]["pause"]["commands"][0]
        self.assertEqual(cmd["exit"], -15)
        self.assertEqual((self.out / cmd["log"]).read_text(), "queued\n")
        self.assertEqual(cmd["stdoutSha256"], hashlib.sha256(b"queued\n").hexdigest())

    def test_supplemental_results(self):
        self.args.catalog = self.root / "other"
        self.args.extra_suite = Path(__file__)
        self.session.catalog["surfacephp/nfc"] = (self.args.catalog, {})
        self.args.profile = ["additional"]
        profiles = Profiles(self.session, Blocked, NotApplicable)
        for status, exit_code in (("N/A", 0), ("PASS", 0), ("BLOCKED", 1), ("FAIL", 1), ("NOT_RUN", 1)):
            with self.subTest(status=status):
                self.session.results.clear()
                dest = profiles.out / "additional"
                dest.mkdir(exist_ok=True)
                (dest / "results.json").write_text(json.dumps({
                    "cases": {"one": {"status": status, "reason": "fixture", "packages": ["nfc"]}}
                }))
                raised = RuntimeError("exit 1") if exit_code else None
                with patch.object(profiles, "command", side_effect=raised):
                    profiles.execute()
                row = self.report()["tests"]["profile/additional"]
                self.assertEqual(row["status"], "FAIL" if status == "NOT_RUN" else status)
                self.assertEqual(row["counts"], {status: 1})
                self.assertEqual(row["reportSha256"], hashlib.sha256((dest / "results.json").read_bytes()).hexdigest())

    def test_supplemental_apple_sources(self):
        self.args.catalog = self.root / "other"
        self.args.extra_suite = Path(__file__)
        self.session.catalog["surfacephp/nfc"] = (self.args.catalog, {})
        self.args.profile = ["additional"]
        self.args.platform = ["ios"]
        self.args.objc_prefix = self.root / "prefix"
        profiles = Profiles(self.session, Blocked, NotApplicable)
        dest = profiles.out / "additional"
        dest.mkdir()
        (dest / "results.json").write_text(json.dumps({"cases": {
            "ios-callbacks": {"status": "PASS", "packages": ["nfc"]}
        }}))
        with patch.object(self.session, "prepare", return_value={"verifiedFiles": 4}) as prepare, \
                patch.object(profiles, "command") as command:
            profiles.execute()
        prepare.assert_called_once_with(profiles.work / "additional-apple", ["nfc"])
        args = command.call_args.args
        self.assertEqual(args[args.index("--installed") + 1], profiles.work / "additional-apple/vendor/surfacephp")
        self.assertEqual(args[args.index("--objc-prefix") + 1], self.args.objc_prefix)
        self.assertEqual(self.report()["tests"]["profile/additional"]["installation"], {"verifiedFiles": 4})

    def test_linux_pairing_uses_installed_launchers(self):
        self.args.profile = ["pairing"]
        version = "1.2.3-rc.4"
        archive = self.root / "catalog/packages" / f"dev-client-{version}.zip"
        archive.parent.mkdir(parents=True)
        with zipfile.ZipFile(archive, "w") as z:
            z.writestr("src/DevClient.php", b"fixture")
        package = {"version": version, "sha256": hashlib.sha256(archive.read_bytes()).hexdigest()}
        self.session.catalog["surfacephp/dev-client"] = (self.root / "catalog", package)
        source = Path(__file__).resolve().parents[1] / "apps/surface-go"
        manifest = json.loads((source / "composer.json").read_bytes())
        pinned = manifest["require"]
        self.session.report["version"] = manifest["provide"]["surfacephp/surface"]
        self.session.packages = {key.split("/")[1]: {"version": value}
                                 for key, value in pinned.items() if key.startswith("surfacephp/")}
        for key, item in self.session.packages.items():
            self.session.catalog["surfacephp/" + key] = (self.root / "catalog", item)
        profiles = Profiles(self.session, Blocked, NotApplicable)
        copies = profiles.work / "Launcher/.surface/local/packages"
        copies.mkdir(parents=True)
        shutil.copyfile(archive, copies / archive.name)
        for rel in ("composer.lock", "vendor/composer/installed.json"):
            dest = profiles.work / "Launcher" / rel
            dest.parent.mkdir(parents=True, exist_ok=True)
            dest.write_text(json.dumps({"packages": [{"name": "surfacephp/dev-client", "version": version}]}))
        launcher = profiles.work / "Launcher/vendor/surfacephp/dev-client/src/DevClient.php"
        launcher.parent.mkdir(parents=True)
        launcher.write_bytes(b"fixture")
        (profiles.work / "Go").mkdir()
        with patch.object(self.session, "run"), patch.object(self.session, "prepare", return_value={}) as prepare, \
                patch.object(profiles, "command") as command:
            profiles.execute()
        prepare.assert_called_once_with(profiles.work / "Go", sorted(self.session.packages))
        self.assertEqual(self.report()["counts"], {"PASS": 4})
        steps = {args[0]: args[1:] for args, _ in command.call_args_list}
        self.assertEqual(steps["builtin-codes"][-1], self.session.sdk / "sdk/autoload.php")
        self.assertEqual(steps["builtin-connection"][-1], self.session.sdk)
        for step in ("standalone-codes", "standalone-connection"):
            self.assertEqual(steps[step][-1], profiles.work / "Launcher/vendor/surfacephp/dev-client/src/DevClient.php")
        self.assertEqual(steps["go-launcher"][-1], profiles.work / "Go/tests/launcher.php")
        self.session.results.clear()
        launcher.write_bytes(b"changed")
        with patch.object(self.session, "run"), patch.object(self.session, "prepare", return_value={}), \
                patch.object(profiles, "command"):
            profiles.execute()
        failed = self.report()["tests"]["profile/preview-standalone"]
        self.assertEqual(failed["status"], "FAIL")
        self.assertIn("differs from packaged source", failed["reason"])

    def test_unknown_selection(self):
        cli = Path(__file__).with_name("acceptance.py")
        for opts in (["--profiles-only"], ["--platform", "ios", "--profile", "pairing"],
                     ["--group", "device", "--combined-only"], ["--group", "empty", "--profile", "cli"],
                     ["--profile", "additional"], ["--profile", "unknown"], ["--report", str(self.out)]):
            result = sp.run([sys.executable, cli, self.root, "--report", self.root / "new", *opts],
                            capture_output=True, text=True)
            self.assertEqual(result.returncode, 2, (opts, result.stderr))
            self.assertFalse((self.root / "new").exists())

    def test_partial_project_matrix(self):
        selected = ["clipboard", "device", "nfc"]
        full = project_groups(selected, False, None)
        self.assertEqual(list(full), ["empty", *selected, "combined"])
        first = project_groups(selected, False, ["clipboard", "empty", "device", "device"])
        second = project_groups(selected, False, ["nfc", "combined"])
        self.assertFalse(first.keys() & second.keys())
        self.assertEqual(first | second, full)
        self.assertEqual(second["combined"], selected)
        self.assertEqual(project_groups(["device"], False, None), {"empty": [], "device": ["device"]})
        self.assertEqual(project_groups(["device"], True, None), {"empty": [], "combined": ["device"]})
        for invalid in ("", "missing", "combined", "surfacephp/device"):
            with self.assertRaisesRegex(RuntimeError, "Unknown project group"):
                project_groups(["device"], False, [invalid])

    def test_cross_build_inputs(self):
        path = self.root / "windows/x64/surface_plugin_test.dll"
        path.parent.mkdir(parents=True)
        path.write_bytes(b"first")
        first = asset_hashes(self.root, ["windows"])
        self.assertEqual(list(first), ["windows/x64/surface_plugin_test.dll"])
        self.assertEqual(asset_hashes(self.root, ["linux"]), {})
        path.write_bytes(b"second")
        self.assertNotEqual(first, asset_hashes(self.root, ["windows"]))
        path.with_name("surface_plugin_alias.dll").symlink_to(path)
        with self.assertRaisesRegex(RuntimeError, "Invalid external build asset"):
            asset_hashes(self.root, ["windows"])

    def test_jvm_evidence(self):
        source = '  scenario("One", test);\n  scenario("Two", () -> start());'
        log = 'PASS One\nPASS Two\n5 calls, 5 completions, 0 failed scenarios\n'
        self.assertEqual(jvm_counts(log, source), {"calls": 5, "completions": 5, "scenarios": 2})
        for invalid in (log.replace("5 completions", "4 completions"), log.replace("0 failed", "1 failed"),
                        log.replace("Two", "One"), log.replace("PASS One\n", ""), log * 2, log + "FAIL Three\n"):
            with self.assertRaises(RuntimeError):
                jvm_counts(invalid, source)

    def test_jvm_groups_without_emulator(self):
        self.args.profile = ["jvm"]
        self.args.platform = ["android"]
        self.args.android_json = None
        profiles = Profiles(self.session, Blocked, NotApplicable)
        with patch.object(profiles, "emulator") as device, patch.object(profiles, "command") as command:
            profiles.execute()
        item = self.report()["tests"]["profile/jvm-plugins"]
        self.assertEqual(item["status"], "BLOCKED")
        self.assertEqual(item["level"], "unit/mock")
        self.assertEqual(len(item["packages"]), 13)
        self.assertNotIn("admob", item["packages"])
        self.assertIn("secure-storage", item["packages"])
        self.assertIn("biometrics", item["packages"])
        command.assert_not_called()
        device.assert_not_called()

    def test_portable_apple_inputs(self):
        # Keep the exported layout distinct from the checkout. The standalone
        # scripts must never fall back to the developer's tests/ or plugins/.
        here = Path(__file__).resolve().parent
        checks = self.root / "checks"
        common = self.root / "platform/apple/plugins"
        zips = self.root / "catalog/packages"
        for directory in (checks, common, zips):
            directory.mkdir(parents=True)
        for name in ("SurfaceApplePlugin.h", "SurfaceApplePlugin.m"):
            shutil.copyfile(here.parent / "platform/apple/plugins" / name, common / name)
        shutil.copyfile(here / "apple_probe_sources.py", checks / "apple_probe_sources.py")
        shutil.copyfile(here / "ios_simulator.py", checks / "ios_simulator.py")
        version = "1.0.0-rc.1"
        packages = {}
        expected = {}
        for target in ("ios", "macos"):
            for ext in ("m", "py"):
                name = f"{target}-probes.{ext}"
                shutil.copyfile(here / name, checks / name)
            expected[target] = runpy.run_path(str(here / name))["PACKAGES"]
        for slug in sorted(set(expected["ios"]) | set(expected["macos"])):
            archive = zips / f"{slug}-{version}.zip"
            key = "surfacephp/" + slug
            with zipfile.ZipFile(archive, "x") as z:
                z.writestr("composer.json", json.dumps(dict(name=key, version=version)))
                for relative in ("native/apple-mobile/Plugin.m", "native/macos/plugin.m", "native/macos/build.sh"):
                    item = zipfile.ZipInfo(relative)
                    item.external_attr = 0o100644 << 16
                    z.writestr(item, f'#define PLUGIN_ID "{slug.replace("-", "_")}"\n')
            packages[key] = dict(version=version, sha256=hashlib.sha256(archive.read_bytes()).hexdigest())
        index = zips.parent / "catalog.json"
        index.write_text(json.dumps(dict(sdk=version, schema=1, packages=packages)))
        (self.root / "versions.json").write_text(json.dumps(dict(
            sdk=version, catalogSha256=hashlib.sha256(index.read_bytes()).hexdigest(),
            plugins={key.split("/")[1]: version for key in packages})))

        def run(target, stage, code):
            path = self.out / f"{target}-{stage}.json"
            result = sp.run([sys.executable, "-B", checks / f"{target}-probes.py", "--check-sources",
                             "--report", path], text=True, capture_output=True, cwd=self.out)
            self.assertEqual(result.returncode, code, result.stderr)
            report = json.loads(path.read_bytes())
            self.assertEqual(report["commands"], [])
            self.assertEqual(report["level"], "analysis")
            self.assertEqual(report["status"], "FAIL" if code else "PASS")
            return report

        for target, names in expected.items():
            report = run(target, "verified", 0)
            self.assertEqual(set(report["source"]["packages"]), set(names))
        with (zips / f"network-{version}.zip").open("ab") as f:
            f.write(b"unexpected")
        self.assertIn("network", run("macos", "damaged", 1)["reason"])
        index.write_text(index.read_text() + " ")
        self.assertIn("SHA-256", run("ios", "damaged", 1)["reason"])

    def test_exit(self):
        self.args.previous = None
        self.args.profiles_only = True
        with patch.object(self.session, "install", return_value=None):
            self.assertEqual(self.session.execute(), 0)
        self.args.report = self.root / "second"
        self.args.report.mkdir()
        other = Acceptance(self.args, self.args.report)
        other.selected = []
        with patch.object(other, "install", return_value=None):
            self.assertEqual(other.execute(), 1)


if __name__ == "__main__":
    os.umask(0o077)
    unittest.main()
