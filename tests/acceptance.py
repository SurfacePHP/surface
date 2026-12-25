#!/usr/bin/env python3
"""Install a local kit in a disposable HOME and verify the selected packages and targets."""
import argparse
import collections
import hashlib
import json
import os
from pathlib import Path
import platform
import re
import shutil
import subprocess as sp
import sys
import tempfile
import time
import zipfile

from acceptance_process import capture, stop_on_term
from android_build import settings as android_settings, template_runtime, verify_badging, verify_dex, verify_runtime


HERE = Path(__file__).resolve().parent
TARGETS = ("linux", "android", "ios", "windows", "macos")
ADS = {"android": "ca-app-pub-3940256099942544~3347511713", "ios": "ca-app-pub-3940256099942544~1458002511"}
ARCHES = ("arm64-v8a", "x86_64")


def require(value, reason):
    if not value:
        raise RuntimeError(reason)


def sha(path):
    with path.open("rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()


def load(path):
    return json.loads(path.read_bytes())


def write(path, value):
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(value, indent=2, ensure_ascii=False) + "\n")
    tmp.replace(path)


def project_groups(selected, combined_only, subset):
    """A project filter never changes the dependencies of the combined app."""
    groups = {"empty": []}
    if not combined_only:
        groups.update((name, [name]) for name in selected)
    if len(selected) > 1 or combined_only:
        groups["combined"] = selected
    if not subset:
        return groups
    missing = set(subset) - groups.keys()
    require(not missing, "Unknown project group: " + ", ".join(sorted(missing)))
    return {key: value for key, value in groups.items() if key in subset}


def asset_hashes(root, targets):
    """Record the cross-built companions available to each project in a split run."""
    if not root:
        return {}
    libraries = {}
    for target, pattern in (("windows", "windows/x64/surface_plugin_*.dll"),
                            ("macos", "macos/*/libsurface_plugin_*.dylib")):
        if target in targets:
            for file in sorted(root.glob(pattern)):
                require(file.is_file() and not file.is_symlink() and file.resolve().is_relative_to(root),
                        "Invalid external build asset: " + file.name)
                libraries[file.relative_to(root).as_posix()] = sha(file)
    return libraries


def verify_kit_versions(folder, catalog, sdk, archive_digest, *, supplemental):
    """Raw build directories can precede export. Check all pins on a distributed kit."""
    manifest = folder.parent / "versions.json"
    if not manifest.exists():
        return {}
    pins = load(manifest)
    require(pins["sdk"] == catalog["sdk"] and pins["catalogSha256"] == sha(folder / "catalog.json"),
            "Release manifest and catalog disagree")
    versions = {name: item["version"] for name, item in catalog["packages"].items()}
    details = {"versionsSha256": sha(manifest)}
    if supplemental:
        expected = pins["packages"]
    else:
        expected = {"surfacephp/" + slug: pin for slug, pin in pins["plugins"].items()}
        expected["surfacephp/dev-client"] = pins["dev-client"]
        artifact = pins["platforms"]["linux-x64"]
        require(artifact == {"url": "surface-sdk-linux-x64.zip", "sha256": archive_digest},
                "Release manifest and SDK archive disagree")
        studio = sdk / "studio"
        compat = (studio / "studio-version").read_text().strip()
        revision = (studio / "studio-revision").read_text().strip()
        marker = studio / "component-version"
        component = marker.read_text().strip() if marker.exists() else compat
        require(compat == pins["sdk"] and component == pins["studio"] and revision == pins["studioBase"],
                "Installed Studio version, SDK compatibility or source revision differs")
        details.update(studioVersion=component, studioBase=revision)
    require(versions == expected, "Release manifest and package versions disagree")
    return details


class Blocked(Exception):
    """The selected test requires a missing tool or another operating system."""


class NotApplicable(Exception):
    """The selected package declares no support for this target."""


class Acceptance:
    def __init__(self, args, work):
        self.args, self.work, self.out = args, work, args.report
        self.home = work / "Temporary Home"
        self.home.mkdir()
        self.sdk = work / "Установка SDK"
        self.cli = self.sdk / "surface"
        self.env = dict(HOME=str(self.home), PATH=os.environ["PATH"], LANG="C.UTF-8", TMPDIR=str(work),
                        XDG_CACHE_HOME=str(self.home / ".cache"), XDG_DATA_HOME=str(self.home / ".local/share"),
                        XDG_CONFIG_HOME=str(self.home / ".config"), SURFACE_INSTALL_DIR=str(self.sdk),
                        COMPOSER_HOME=str(self.home / "composer"), COMPOSER_DISABLE_NETWORK="1")
        self.fixtures = load(args.fixtures) if args.fixtures else {}
        self.results = {}
        self.report = {
            "schema": 1, "command": sys.argv, "runnerSha256": sha(Path(__file__)),
            "processRunnerSha256": sha(HERE / "acceptance_process.py"),
            "androidBuildSha256": sha(HERE / "android_build.py"),
            "packageAbiSha256": sha(HERE / "package-abi.py"),
            "packageFixtureSha256": sha(HERE / "runtime/package/app.php"),
            "fixturesSha256": sha(args.fixtures) if args.fixtures else None,
            "host": platform.platform(), "python": platform.python_version(), "tests": self.results,
            "targets": args.platform, "levels": {"linux": "standalone --check and native ABI",
                "android": "plugin configuration" if args.check_only else "dual-ABI APK build and manifest",
                "ios": "plugin configuration and link inputs", "windows": "native library selection",
                "macos": "native library selection"},
        }

    def save(self):
        self.report["counts"] = dict(collections.Counter(t["status"] for t in self.results.values()))
        write(self.out / "results.json", self.report)

    def case(self, key, level, expectation, action):
        require(key not in self.results, "Duplicate test: " + key)
        item = self.results[key] = {"level": level, "expected": expectation, "commands": [], "status": "NOT_RUN"}
        self.current = item
        start = time.monotonic()
        self.save()
        try:
            item.update(action() or {})
            item["status"] = "PASS"
        except KeyboardInterrupt:
            item.update(status="FAIL", reason="Test interrupted")
            raise
        except Exception as error:
            item["status"] = "BLOCKED" if isinstance(error, (Blocked, FileNotFoundError)) else "FAIL"
            if isinstance(error, NotApplicable):
                item["status"] = "N/A"
            item["reason"] = str(error)[:1600]
        finally:
            item["seconds"] = round(time.monotonic() - start, 3)
            self.save()
        print(key, item["status"], item.get("reason", "")[:300], flush=True)
        return item["status"] == "PASS"

    def run(self, *cmd, cwd=None, env=None, timeout=120, expect=None, log=None):
        cwd = cwd or self.work
        args = list(map(str, cmd))
        command = {"argv": args, "cwd": str(cwd)}
        if expect:
            command["expectedError"] = expect
        self.current["commands"].append(command)
        if log:
            command["log"] = str(log.relative_to(self.out))
            self.save()
        try:
            output = capture(command, self.out, {**self.env, **(env or {})}, timeout, log=log)
        except sp.TimeoutExpired as error:
            raise RuntimeError(f"{Path(args[0]).name} timed out after {timeout}s; see {command['log']}") from error
        if expect:
            require(command["exit"] and expect in output, f"Expected failure containing {expect}: {output[-1000:]}")
        elif command["exit"]:
            raise RuntimeError(f"{Path(args[0]).name} exited {command['exit']}: {output[-1300:]}")
        return output.strip()

    def php(self, script, *args, **options):
        env = dict(options.pop("env", {}), LD_LIBRARY_PATH=str(self.sdk / "lib"))
        return self.run(self.sdk / "php.bin", "-n", self.sdk / script, *args, env=env, **options)

    def install(self):
        version, digest = (self.args.release / "install-linux-x64.txt").read_text().split()
        self.report.update(version=version, sdkSha256=digest)
        require(sha(self.args.release / "surface-sdk-linux-x64.zip") == digest, "SDK archive checksum mismatch")
        self.run("sh", self.args.release / "install.sh", "--from", self.args.release)
        require(self.run(self.cli, "--version") == "SurfacePHP " + version, "Wrong SDK")
        require("plugin add" in self.run(self.cli, "--help"), "Missing plugin CLI")
        require(not any((self.sdk / n).exists() for n in ("packages", "plugins")), "Unexpected bundled plugin directory")
        self.report["php"] = self.run(self.sdk / "php.bin", "-n", "-v", env={"LD_LIBRARY_PATH": str(self.sdk / "lib")}).splitlines()[0]
        self.libraries = load(self.sdk / "plugin-assets.json")
        self.catalog = {}
        self.packages = {}
        for folder in [self.args.release / "catalog"] + ([self.args.catalog] if self.args.catalog else []):
            path = folder / "catalog.json"
            catalog = load(path)
            require(catalog["schema"] == 1 and catalog["sdk"] == version, "Wrong catalog version")
            if folder == self.args.catalog:
                self.env.update(SURFACE_PLUGIN_CATALOG=str(folder), SURFACE_PLUGIN_CATALOG_SHA256=sha(path))
            pins = verify_kit_versions(folder, catalog, self.sdk, digest, supplemental=folder == self.args.catalog)
            self.report.setdefault("catalogs", []).append({"sha256": sha(path), "entries": len(catalog["packages"]), **pins})
            for name, entry in catalog["packages"].items():
                require(re.fullmatch("surfacephp/[a-z][a-z0-9-]+", name) and name not in self.catalog, "Invalid package")
                self.catalog[name] = (folder, entry)
                if name != "surfacephp/dev-client":
                    self.packages[name.split("/")[1]] = entry
        shown = dict(line.split() for line in self.run(self.cli, "plugin", "list").splitlines())
        require(shown == {n: item["version"] for n, (_, item) in self.catalog.items()}, "Plugin inventory differs")
        self.selected = sorted(set(self.args.package or self.packages))
        require(self.selected and not set(self.selected) - self.packages.keys(), "Unknown or empty plugin selection")
        self.report["selection"] = {p: self.packages[p] for p in self.selected}
        if not self.args.profiles_only:
            self.report["assetHashes"] = asset_hashes(self.args.assets, self.args.platform)
            self.report["androidRuntime"] = (
                template_runtime(self.sdk / "android")
                if "android" in self.args.platform and not self.args.check_only else {}
            )
            self.report["projects"] = project_groups(self.selected, self.args.combined_only, self.args.group)
        return {"plugins": len(self.packages), "selected": len(self.selected), "cliSha256": sha(self.cli)}

    def prepare(self, project, names):
        self.run(self.cli, "new", project)
        if names:
            self.run(self.cli, "plugin", "add", *names, cwd=project)
        shutil.copyfile(HERE / "runtime/package/app.php", project / "app.php")
        self.entries = {}
        count = 0
        if names:
            packages = load(project / "vendor/composer/installed.json")["packages"]
            expected = {"surfacephp/" + p: self.packages[p]["version"] for p in names}
            for rows in (packages, load(project / "composer.lock")["packages"]):
                require(len(rows) == len(expected) and {p["name"]: p["version"] for p in rows} == expected,
                        "Unexpected package set in Composer metadata")
            require(load(project / "composer.json")["provide"]["surfacephp/surface"] == self.report["version"],
                    "Wrong SDK provided to Composer")
            for package in packages:
                name = package["name"]
                slug = name.split("/")[1]
                folder, entry = self.catalog[name]
                file = f"{slug}-{entry['version']}.zip"
                archive = project / ".surface/local/packages" / file
                require(sha(archive) == sha(folder / "packages" / file) == entry["sha256"], "Changed ZIP: " + slug)
                root = project / "vendor" / name
                with zipfile.ZipFile(archive) as z:
                    contents = z.namelist()
                    require(len(contents) == len(set(contents)), "Duplicate archive member")
                    require(set(contents) == {f.relative_to(root).as_posix() for f in root.rglob("*") if f.is_file()},
                            "Composer file set differs: " + name)
                    for relative in contents:
                        target = root / relative
                        require(not target.is_symlink() and target.resolve().is_relative_to(root)
                                and target.read_bytes() == z.read(relative), "Modified mirror: " + relative)
                        count += 1
                meta = package["extra"]["surfacephp"]
                require(meta.get("abi", 1) == 1 and "surfacephp/surface" in package["require"], "Incompatible ABI")
                if "plugin" in meta:
                    require(meta["plugin"] == slug.replace("-", "_"), "Plugin id mismatch")
                self.entries[slug] = meta
                for key, digest in entry["native"].items():
                    require(sha(project / ".surface/local/native" / key) == digest, "Changed companion library")
        features = sorted({f for m in self.entries.values() for f in m.get("features", [])})
        require(self.php("plugins.php", "features", project) == ",".join(features), "Wrong NSH features")
        (project / ".env.local").write_text("FIXTURE=omit\n")
        return {"packages": names, "verifiedFiles": count, "features": features,
                "fixtureSha256": sha(project / "app.php")}

    def native(self, os_name):
        return {meta["plugin"] for meta in self.entries.values()
                if "plugin" in meta and os_name in meta.get("desktopPlatforms", ["linux", "macos", "windows"])}

    def desktop(self, project, target, group):
        platforms = ["linux"] if target == "linux" else ["windows/x64"] if target == "windows" else ["macos/arm64", "macos/x86_64"]
        checked = {}
        ids = self.native(target)
        if target == "linux":
            marker = "Loaded packages: " + str(len(self.entries))
            require(marker in self.run(self.cli, "check", project), "Missing plugin classes at runtime")
            bundle = project.parent / "Standalone bundle"
            self.run(self.cli, "build", project, bundle)
            require(not (bundle / "app/.surface").exists() and not (bundle / "app/.env.local").exists(),
                    "Packaged local state")
            require(sha(bundle / "app/app.php") == sha(project / "app.php"), "Unexpected entry file")
            require(marker in self.run(bundle / "surface", "--check"), "Standalone startup failed")
        for target_path in platforms:
            prefix, extension = {"windows": ("", "dll"), "linux": ("lib", "so"), "macos": ("lib", "dylib")}[target]
            paths = {f"{prefix}surface_plugin_{plugin}.{extension}": plugin for plugin in ids}
            if target == "linux":
                libraries = bundle / "lib/plugins"
            else:
                libraries = project.parent / "selected" / target_path
                fallback = self.args.assets or (self.sdk / "plugins")
                if any(not (fallback / target_path / lib).is_file()
                       and not (project / ".surface/local/native" / target_path / lib).is_file()
                       and f"{target_path}/{lib}" not in self.libraries for lib in paths):
                    raise Blocked(f"Supply {target_path} build outputs via --assets")
                self.php("plugins.php", "stage", project, target_path, libraries, fallback)
            require({p.name for p in libraries.iterdir()} == set(paths), "Unexpected native library set")
            for file, plugin in paths.items():
                key = f"{target_path}/{file}"
                expected = self.libraries.get(key) or self.packages[plugin.replace("_", "-")]["native"].get(key)
                if not expected and self.args.assets:
                    expected = self.report["assetHashes"].get(key)
                path = libraries / file
                require(sha(path) == expected, "Wrong native companion: " + key)
                if target == "linux":
                    self.run(sys.executable, HERE / "package-abi.py", path, plugin)
                elif target == "windows":
                    exports = self.run("llvm-readobj", "--coff-exports", path)
                    require("COFF-x86-64" in exports and all(f"Name: surface_plugin_{symbol}" in exports
                            for symbol in ("id", "abi_version", "call", "free")), "Invalid Windows DLL")
                checked[key] = expected
        return {"libraries": checked}

    def ios(self, project):
        env = {**self.fixtures.get("ios", {}), "SURFACE_ADMOB_APP_ID": ADS["ios"]}
        cmd = [self.cli, "check", project, "--platform", "ios"]
        if "admob" in self.entries:
            self.run(*cmd, env={**env, "SURFACE_ADMOB_APP_ID": "invalid"}, expect="Missing or invalid SURFACE_ADMOB_APP_ID")
        output = self.run(*cmd, env=env)
        require("iOS plugin configuration OK" in output, "iOS check failed")
        link = self.php("mobile.php", "ios-link", project, env=env)
        ids = {}
        for name, meta in self.entries.items():
            if "plugin" not in meta:
                continue
            source = project / "vendor/surfacephp" / name / "native/apple-mobile/Plugin.m"
            require(meta["plugin"] in output.splitlines() and source.is_file(), "Missing Apple backend: " + name)
            ids[name] = sha(source)
            for kind in ("libraries", "frameworks", "weakFrameworks", "xcframeworks"):
                for entry in meta.get("ios", {}).get(kind, []):
                    require(kind + " " + entry in link, "Missing iOS link input: " + entry)
        return {"sources": ids, "link": link.splitlines()}

    def android(self, project, group):
        app = "dev.surfacephp.test." + "p" + group.replace("-", "")
        env = {"SURFACE_ANDROID_APP_ID": app, "SURFACE_ANDROID_LABEL": "Surface Test",
               "SURFACE_ADMOB_APP_ID": ADS["android"]}
        for key in ("ANDROID_HOME", "ANDROID_SDK_ROOT", "JAVA_HOME", "GRADLE", "GRADLE_USER_HOME"):
            if key in os.environ:
                env[key] = os.environ[key]
        env.update(android_settings(self.report["version"]))
        android = {m["plugin"]: m["android"] for m in self.entries.values() if "android" in m}
        registry = {key: d["class"] for key, d in android.items()}
        native = sorted(m["plugin"] for m in self.entries.values() if "plugin" in m and "android" not in m)
        cmd = [self.cli, "check", project, "--platform", "android"]
        for name, meta in self.entries.items():
            if not meta.get("android", {}).get("generatedLibraries"):
                continue
            settings = self.fixtures.get("android", {}).get(name)
            if not settings:
                raise Blocked(f"Supply synthetic {name} resources via --fixtures")
            self.run(*cmd, env=env, expect="Missing or unsafe Android library")
            path = project.parent / "input.json"
            path.write_text(json.dumps(settings["input"]).replace("%APPLICATION_ID%", app))
            command = settings["command"]
            require(re.fullmatch("[a-z][a-z0-9-]+", command), "Invalid configuration tool")
            tool = project / "vendor" / "surfacephp" / name / "bin" / command
            self.php(tool, path, app, env=env, cwd=project)
            self.run(*cmd, env={**env, "SURFACE_ANDROID_APP_ID": app + ".other"}, expect="Missing or unsafe Android library")
        if "admob" in self.entries:
            self.run(*cmd, env={**env, "SURFACE_ADMOB_APP_ID": "invalid"}, expect="Missing or invalid SURFACE_ADMOB_APP_ID")
        output = self.run(*cmd, env=env)
        require("Android plugin configuration OK" in output, "Android check failed")
        discovered = json.loads(self.php("plugins.php", "discover", project, env=env))
        require({k: v["class"] for k, v in discovered.items() if v} == registry
                and sorted(k for k, v in discovered.items() if not v) == native, "Android discovery mismatch")
        item = {"registry": registry, "native": native, "id": app}
        if self.args.check_only:
            return item
        sdk = env.get("ANDROID_SDK_ROOT") or env.get("ANDROID_HOME")
        if not sdk or not (Path(sdk) / "platforms/android-36/android.jar").is_file():
            raise Blocked("Set ANDROID_HOME to a local Android SDK 36 installation")
        if any(d.get("maven") for d in android.values()) and not shutil.which(env.get("GRADLE", "gradle")):
            raise Blocked("Set GRADLE to Gradle 8.14.5 and prefetch the plugin dependencies")
        apk = project.parent / (group + ".apk")
        self.run(self.cli, "build", project, apk, "--platform", "android", env=env, timeout=720)
        tools = Path(sdk) / "build-tools/36.0.0"
        self.run(tools / "apksigner", "verify", apk, env=env)
        item["compressedRuntimeSha256"] = verify_runtime(apk, self.report["androidRuntime"])
        item.update(verify_badging(self.run(tools / "aapt", "dump", "badging", apk), env))
        dump = self.run(tools / "aapt", "dump", "permissions", apk)
        tree = self.run(tools / "aapt", "dump", "xmltree", apk, "AndroidManifest.xml")
        require("package: " + app in dump.splitlines(), "Wrong APK ID")
        permissions = set(re.findall(r"uses-permission: name='([^']+)'", dump))
        expected = {"android.permission.INTERNET"} | {p for d in android.values() for p in d.get("permissions", [])}
        for name, permission in (("push", "POST_NOTIFICATIONS"), ("speech", "RECORD_AUDIO")):
            if name in self.entries:
                expected.add("android.permission." + permission)
        require(expected <= permissions, f"Missing permissions: {expected - permissions}")
        unexpected = permissions - expected
        require(not unexpected.intersection("android.permission." + p for p in (
            "READ_PHONE_STATE", "READ_EXTERNAL_STORAGE", "WRITE_EXTERNAL_STORAGE", "READ_CONTACTS", "WRITE_CONTACTS",
            "ACCESS_FINE_LOCATION", "ACCESS_COARSE_LOCATION", "ACCESS_BACKGROUND_LOCATION", "CAMERA", "RECORD_AUDIO",
            "BLUETOOTH_SCAN", "BLUETOOTH_CONNECT", "NFC", "VIBRATE")), "Undeclared sensitive permissions: " + str(sorted(unexpected)))
        has_deps = any(d.get("maven") for d in android.values())
        if not has_deps:
            require(not unexpected, "Extra permissions: " + str(unexpected))
            require(tree.count("E: service ") == int("background_tasks" in registry), "Extra service")
        require(("dev.surfacephp.plugins.background_tasks.DeferredJob" in tree) == ("background_tasks" in registry),
                "Background service mismatch")
        require((ADS["android"] in tree) == ("admob" in registry), "AdMob configuration mismatch")
        with zipfile.ZipFile(apk) as z:
            paths = set(z.namelist())
            require(len(paths) == len(z.namelist()), "Duplicate APK path")
            require(not any(p.split("/")[-1] == "host-api.jar" for p in paths), "Build-only host JAR in APK")
            require(json.loads(z.read("assets/surface-plugins.json")) == registry, "Java registry mismatch")
            base = "assets/surface-app/app/project/"
            require(z.read(base + "app.php") == (project / "app.php").read_bytes(), "Entry file mismatch")
            require(not any(path.startswith(base) and (path.startswith((base + ".surface/", base + ".env"))
                        or path.endswith((".aar", ".jar", ".dex", ".keystore", ".jks", ".key"))) for path in paths),
                    "Leaked project state or build inputs")
            if self.entries:
                require(z.read(base + "vendor/composer/installed.json") ==
                        (project / "vendor/composer/installed.json").read_bytes(), "Wrong embedded packages")
            item["dexCount"] = verify_dex(z, registry.values(), scanner="qr_scanner" in registry)
            extra_jni = {}
            for arch in ARCHES:
                libraries = {p.split("/")[-1] for p in paths if p.startswith(f"lib/{arch}/")}
                needed = {"libphp.so", "libnsh.so"} | {f"libsurface_plugin_{k}.so" for k in native}
                extra = libraries - needed
                require(needed <= libraries and not any(f.startswith("libsurface_plugin_") for f in extra)
                        and (not extra or has_deps), f"Invalid {arch} libraries: {libraries ^ needed}")
                for k in native:
                    lib = f"libsurface_plugin_{k}.so"
                    require(hashlib.sha256(z.read(f"lib/{arch}/{lib}")).hexdigest() ==
                            self.libraries[f"android/{arch}/{lib}"], "Changed Android library")
                extra_jni[arch] = sorted(extra)
        item.update(apkSha256=sha(apk), permissions=sorted(permissions), mergedPermissions=sorted(unexpected),
                    extraJni=extra_jni, services=tree.count("E: service "), bytes=apk.stat().st_size)
        if self.args.keep_apks:
            dest = self.out / "apks"
            dest.mkdir(exist_ok=True)
            shutil.copyfile(apk, dest / apk.name)
        return item

    def group(self, name, packages):
        with tempfile.TemporaryDirectory(dir=self.work, prefix="case-") as directory:
            project = Path(directory) / "Проект Ω"
            if not self.case(f"composer/{name}", "runtime", "Install exact packages independently and verify mirrors",
                             lambda: self.prepare(project, packages)):
                return
            for target in self.args.platform:
                check = self.report["levels"][target]
                if target == "android":
                    self.case(f"{target}/{name}", "analysis" if self.args.check_only else "build", check,
                              lambda: self.android(project, name))
                elif target == "ios":
                    self.case(f"{target}/{name}", "analysis", check, lambda: self.ios(project))
                else:
                    self.case(f"{target}/{name}", "runtime" if target == "linux" else "build", check,
                              lambda: self.desktop(project, target, name))
            if packages:
                self.case(f"remove/{name}", "runtime", "Remove only managed packages and verify rediscovery",
                          lambda: self.remove(project, packages))

    def remove(self, project, packages):
        self.run(self.cli, "plugin", "remove", *packages, cwd=project)
        require(load(project / "vendor/composer/installed.json")["packages"] == [], "Packages retained")
        require(self.php("plugins.php", "features", project) == "" and
                json.loads(self.php("plugins.php", "discover", project)) == {}, "Plugin still registered")
        require(not (project / ".surface/local/native").exists(), "Unused native libraries retained")

    def execute(self):
        if not self.case("install", "runtime", "Local installer, SDK version, inventory and help", self.install):
            return 1
        if self.args.previous:
            self.case("upgrade", "runtime", "Corruption, upgrade, rollback and restore with real SDKs",
                      lambda: {"result": self.run(sys.executable, HERE / "local-release.py", self.args.release,
                                                 "--previous", self.args.previous, timeout=600).splitlines()[-1]})
        if not self.args.profiles_only:
            for name, packages in self.report["projects"].items():
                self.group(name, packages)
        if self.args.profile:
            from acceptance_profiles import Profiles
            Profiles(self, Blocked, NotApplicable).execute()
        return int(any(v["status"] not in ("PASS", "N/A") for v in self.results.values()))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("release", type=Path, help="Local Linux x64 release directory")
    parser.add_argument("--report", required=True, type=Path, help="New directory for results.json")
    parser.add_argument("--catalog", type=Path, help="Optional trusted supplemental catalog")
    parser.add_argument("--fixtures", type=Path, help="Optional synthetic mobile settings JSON")
    parser.add_argument("--assets", type=Path, help="Cross-build output root, e.g. containing windows/x64")
    parser.add_argument("--previous", type=Path, help="Also exercise migration from this previous release")
    parser.add_argument("--package", action="append", help="Package slug or full Composer name; repeat to combine")
    parser.add_argument("--platform", choices=TARGETS, action="append", help="Target(s) to validate (default linux)")
    parser.add_argument("--check-only", action="store_true", help="Check Android configuration without building APKs")
    projects = parser.add_mutually_exclusive_group()
    projects.add_argument("--combined-only", action="store_true", help="Skip the individual projects")
    projects.add_argument("--group", action="append", help="Run just this project: empty, a selected package slug, or "
                          "combined. Repeat to check several projects without changing the selected package set.")
    parser.add_argument("--keep-apks", action="store_true", help="Save test APKs alongside results.json")
    if (HERE / "acceptance_profiles.py").is_file():
        from acceptance_profiles import options
        options(parser)
    else:
        # Minimal distribution checks have no source or GUI dependencies.
        parser.set_defaults(profile=[], profiles_only=False)
    args = parser.parse_args()
    args.platform = list(dict.fromkeys(args.platform or ["linux"]))
    if args.package:
        args.package = [p.removeprefix("surfacephp/") for p in args.package]
    if args.profiles_only and (not args.profile or args.combined_only or args.check_only):
        parser.error("--profiles-only requires --profile and cannot be combined with project filters")
    if args.group and args.profile:
        parser.error("--group is only for package checks; run functional profiles separately")
    if args.profile:
        from acceptance_profiles import validate
        validate(parser, args)
    if args.report.exists() or args.report.is_symlink():
        parser.error("Choose a fresh report directory")
    for key in ("release", "report", "catalog", "fixtures", "previous", "assets"):
        if value := getattr(args, key):
            setattr(args, key, value.resolve())
    os.umask(0o077)
    stop_on_term()
    args.report.mkdir(parents=True)
    with tempfile.TemporaryDirectory(prefix="surface-acceptance-") as folder:
        session = Acceptance(args, Path(folder))
        try:
            return session.execute()
        finally:
            results = session.out / "results.json"
            if results.is_file():
                print("Results SHA-256:", sha(results), flush=True)
            print("Results:", results, session.report.get("counts", {}), flush=True)


if __name__ == "__main__":
    sys.exit(main())
