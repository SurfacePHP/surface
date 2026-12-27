"""Functional tests for the source distribution. All children use an isolated SDK."""
from collections import Counter
import hashlib
import json
import os
from pathlib import Path
import re
import runpy
import shutil
import sys
import zipfile


HERE = Path(__file__).resolve().parent
ROOT = HERE.parent
PYTHON = sys.executable
TARGETS = {
    "cli": {"linux"}, "studio": {"linux"}, "native": {"linux", "android"},
    "web": {"linux", "android"}, "frameworks": {"linux", "android"},
    "plugins": {"linux", "android"}, "pairing": {"linux", "android"}, "third-party": {"android"},
    "jvm": {"android"},
    "apple": {"macos", "ios"}, "windows": {"windows"}, "additional": {"linux", "android", "windows", "macos", "ios"},
}
NSH = {"editor", "rich-editor", "terminal", "charts", "math", "syntax-highlight", "emoji-picker", "push", "speech", "photos"}


def sha(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def options(parser):
    parser.add_argument("--profile", choices=sorted(TARGETS), action="append", default=[],
                        help="Also run functional tests for a selected platform; repeat for several")
    parser.add_argument("--profiles-only", action="store_true", help="Install and run profiles without the package build matrix")
    parser.add_argument("--objc-prefix", type=Path, help="Local GNUstep prefix for apple and additional callback suites")
    parser.add_argument("--android-json", type=Path, default=os.getenv("SURFACE_ANDROID_JSON_JAR"),
                        help="Pinned Vaadin android-json JAR for the JVM tests")
    parser.add_argument("--web-fixtures", type=Path, default=os.getenv("SURFACE_WEB_FIXTURES"),
                        help="Prepared Laravel and Symfony projects")
    parser.add_argument("--wine-php", type=Path, help="PHP 8.5.12 NTS with ext/php_ffi.dll for optional Wine checks")
    parser.add_argument("--wine-redist", type=Path, help="Verified VC_redist.x64.exe for the temporary prefix")
    parser.add_argument("--extra-suite", type=Path, help="Trusted local Python test entry point for --profile additional")


def validate(parser, args):
    args.profile = list(dict.fromkeys(args.profile))
    for name in args.profile:
        if not TARGETS[name].intersection(args.platform):
            parser.error(f"--profile {name} requires --platform from {', '.join(sorted(TARGETS[name]))}")
    if "additional" in args.profile and not (args.extra_suite and args.catalog):
        parser.error("Use --catalog and --extra-suite with --profile additional")
    if args.check_only and "android" in args.platform and any("android" in TARGETS[n] for n in args.profile):
        parser.error("--check-only cannot run mobile profiles")
    for key in ("web_fixtures", "objc_prefix", "wine_php", "wine_redist", "extra_suite", "android_json"):
        if path := getattr(args, key):
            setattr(args, key, path.resolve())


class Profiles:
    def __init__(self, session, blocked, na):
        self.session, self.blocked, self.na = session, blocked, na
        self.args, self.cli, self.work = session.args, session.cli, session.work
        self.out = session.out / "profiles"
        self.out.mkdir()
        session.report["profiles"] = self.args.profile
        session.report["profileRunnerSha256"] = sha(Path(__file__))
        self.selected = set(session.selected)
        self.public = {name for name in self.selected
                       if session.catalog["surfacephp/" + name][0] == self.args.release / "catalog"}
        self.env = {k: v for k, v in os.environ.items() if k in (
            "ANDROID_HOME", "ANDROID_SDK_ROOT", "JAVA_HOME", "GRADLE", "GRADLE_USER_HOME", "TESSDATA_PREFIX",
            "SURFACE_TEST_XVFB", "SURFACE_PLAYWRIGHT", "SURFACE_CHROMIUM", "SURFACE_ANDROID_EMULATOR_SDK",
            "SURFACE_TEST_LOOPBACK_NS",
            "CARGO_BUILD_JOBS", "CARGO_PROFILE_DEV_DEBUG", "CARGO_INCREMENTAL", "SURFACE_ANDROID_RAM_MB",
            "SURFACE_ANDROID_BOOT_TIMEOUT", "RAYON_NUM_THREADS", "OMP_NUM_THREADS", "OMP_THREAD_LIMIT",
            "MAGICK_THREAD_LIMIT", "OPENBLAS_NUM_THREADS", "GOMAXPROCS", "CMAKE_BUILD_PARALLEL_LEVEL",
        )}
        self.env.update(CARGO_HOME=os.getenv("CARGO_HOME", str(Path.home() / ".cargo")),
                        RUSTUP_HOME=os.getenv("RUSTUP_HOME", str(Path.home() / ".rustup")),
                        CARGO_NET_OFFLINE="true", SURFACE_SDK=str(self.cli), SURFACE_GRADLE_OFFLINE="1",
                        SURFACE_ANDROID_EPHEMERAL="1", XDG_RUNTIME_DIR=str(self.work / "run"),
                        PYTHONDONTWRITEBYTECODE="1", DOTNET_CLI_TELEMETRY_OPTOUT="1", POWERSHELL_TELEMETRY_OPTOUT="1")
        (self.work / "run").mkdir(mode=0o700)
        self.env.setdefault("SURFACE_ANDROID_RAM_MB", "1536")

    def command(self, name, *args, timeout=360, tools=(), **settings):
        # Use a new network namespace for every test, including the browser,
        # external SDKs and ADB. Fail closed if the host cannot isolate it.
        for tool in ["bash", "unshare", "setpriv", "ip", str(args[0]), *tools]:
            if not shutil.which(tool, path=self.session.env["PATH"]):
                raise self.blocked("Required test tool is missing: " + tool)
        cmd = ["bash", HERE / "loopback-only.sh", *args]
        inputs = {str(p): sha(p) for p in cmd if isinstance(p, Path) and p.is_file()
                  and p.suffix in (".php", ".py", ".ps1", ".sh", ".apk")}
        self.session.current.setdefault("inputs", {}).update(inputs)
        return self.session.run(*cmd, env={**self.env, **settings}, timeout=timeout,
                                cwd=ROOT, log=self.out / (name + ".log"))

    def case(self, name, level, expected, action, packages=()):
        def check():
            item = self.session.current
            item["packages"] = sorted(packages)
            try:
                action()
            finally:
                path = self.out / name
                if path.exists():
                    item["evidence"] = {str(p.relative_to(self.out)): sha(p) for p in sorted(path.rglob("*"))
                                        if p.is_file() and not p.is_symlink()}
        return self.session.case("profile/" + name, level, expected, check)

    def test(self, name, expected, *cmd, packages=(), level="runtime", **options):
        return self.case(name, level, expected, lambda: self.command(name, *cmd, **options), packages)

    def linux(self, profile):
        # Xvfb has no hardware buffer sharing. Keep WebKit's sandbox enabled
        # and use software compositing for the two browser fixtures only.
        browser = {"WEBKIT_DISABLE_DMABUF_RENDERER": "1", "GSK_RENDERER": "cairo"} if self.env.get("SURFACE_TEST_XVFB") else {}
        if profile == "cli":
            self.test("cli", "CLI, NSH protocols, errors and standalone variants",
                      "bash", HERE / "cli.sh", self.cli, SURFACE_TEST_CORE="1")
            self.test("cli-packages", "Offline update, dry run, conflicting edits, recovery and removal",
                      "php", HERE / "local-plugins.php", self.cli)
            self.test("cli-versions", "Refuse implicit downgrades of the SDK, manifest and locked dependencies",
                      "php", HERE / "local-version-guard.php", self.cli)
            self.test("cli-runtime", "Installed ELF dependencies, stripping, packed relocation tags and Web marker",
                      PYTHON, HERE / "linux-runtime.py", self.cli, tools=("readelf", "ldd"))
        elif profile == "pairing":
            self.linux_pairing()
        elif profile == "studio":
            self.test("studio", "Fresh launcher install, import, Device, reload, recovery, export and standalone input",
                      "php", HERE / "studio-browser.php", self.out / "studio", self.args.release / "start-studio.sh")
        elif profile == "native":
            for case in ("contracts", "sizing", "reload", "main", "finance"):
                settings = {} if case == "main" else {"SURFACE_" + case.upper() + "_ONLY": "1"}
                self.test("native-" + case, "Native interaction: " + case, "php", HERE / "gui.php",
                          self.out / ("native-" + case), **settings)
            self.test("native-idle", "Stop idle PHP polling and resume for callbacks and nested requests",
                      "php", HERE / "linux-idle.php", self.out / "native-idle")
        elif profile == "web":
            for name in ("web", "hybrid"):
                self.test(name, "App lifecycle and visible content: " + name, "php", HERE / "web-gui.php",
                          *(["--hybrid"] if name == "hybrid" else []), SURFACE_WEB_EVIDENCE=str(self.out / name),
                          **browser)
            self.test("web-plugins", "Allowed and denied plugin routes, child process cleanup",
                      PYTHON, HERE / "web-plugins.py", self.cli, self.out / "web-plugins")
        elif profile == "frameworks":
            def frameworks():
                fixtures = self.fixtures()
                env = dict(SURFACE_WEB_FIXTURES=str(fixtures), SURFACE_WEB_EVIDENCE=str(self.out / "frameworks"))
                self.command("frameworks-http", "php", HERE / "web-frameworks/verify.php",
                             PHP_BIN=str(self.session.sdk / "php.bin"), LD_LIBRARY_PATH=str(self.session.sdk / "lib"), **env)
                self.command("frameworks-ui", "php", HERE / "web-frameworks/gui.php", **env, **browser)
            self.case(profile, "runtime", "Laravel and Symfony HTTP, CSRF, UI, files and persisted sessions", frameworks)
        elif profile == "plugins":
            self.linux_plugins()

    def linux_pairing(self):
        sdk = self.session.sdk
        autoload = sdk / "sdk/autoload.php"
        self.test("preview-protocol", "Authentication, protocol negotiation, adaptive features and reload",
                  "php", HERE / "preview-protocol.php", self.cli)

        def dev_client(custom):
            extra = []
            name = "standalone" if custom else "builtin"
            if custom:
                project = self.work / "Launcher"
                self.session.run(self.cli, "new", project)
                self.session.run(self.cli, "plugin", "add", "dev-client", cwd=project)
                package = "surfacephp/dev-client"
                folder, entry = self.session.catalog[package]
                archive = f"dev-client-{entry['version']}.zip"
                if folder != self.args.release / "catalog":
                    raise RuntimeError("Expected the public launcher package")
                local = project / ".surface/local/packages" / archive
                if not sha(local) == entry["sha256"] == sha(folder / "packages" / archive):
                    raise RuntimeError("Unexpected launcher archive")
                for manifest in ("composer.lock", "vendor/composer/installed.json"):
                    rows = json.loads((project / manifest).read_bytes())["packages"]
                    if [(row["name"], row["version"]) for row in rows] != [(package, entry["version"])]:
                        raise RuntimeError("Unexpected launcher installation: " + manifest)
                launcher = project / "vendor" / package / "src/DevClient.php"
                with zipfile.ZipFile(local) as z:
                    if launcher.is_symlink() or launcher.read_bytes() != z.read("src/DevClient.php"):
                        raise RuntimeError("Installed launcher differs from packaged source")
                extra.append(launcher)
                self.session.current["launcher"] = entry
            self.command(name + "-codes", "php", HERE / "launcher-pairing.php", autoload, *extra)
            self.command(name + "-connection", "php", HERE / "dev-client.php", sdk, *extra)

        for custom in (False, True):
            self.case("preview-" + ("standalone" if custom else "builtin"), "runtime/mock",
                      "QR validation, late callback, real preview, plugin dispatch, reload and disconnect",
                      lambda custom=custom: dev_client(custom))

        def go():
            source = ROOT / "apps/surface-go"
            manifest = json.loads((source / "composer.json").read_bytes())
            packages = {k.removeprefix("surfacephp/"): v for k, v in manifest["require"].items()
                        if k.startswith("surfacephp/")}
            if (set(packages) != {k.split("/")[1] for k, (folder, _) in self.session.catalog.items()
                                 if folder == self.args.release / "catalog"
                                 and k not in ("surfacephp/dev-client", "surfacephp/admob")}
                    or len(packages) != 33 or manifest["provide"]["surfacephp/surface"] != self.session.report["version"]
                    or any(self.session.packages[k]["version"] != v for k, v in packages.items())):
                raise RuntimeError("Go source and kit package versions differ")
            project = self.work / "Go"
            item = self.session.current
            item["installation"] = self.session.prepare(project, sorted(packages))
            (project / "tests").mkdir()
            for name in ("app.php", "Servers.php", "tests/launcher.php"):
                shutil.copyfile(source / name, project / name)
                item.setdefault("goSources", {})[name] = sha(project / name)
            self.command("go-launcher", "php", project / "tests/launcher.php", SURFACE_AUTOLOAD=str(autoload))

        self.case("go-launcher", "runtime/mock", "Go navigation, history, QR and clipboard cancellation on the installed SDK", go)

    def fixtures(self):
        src = self.args.web_fixtures
        dst = self.work / "frameworks"
        if not src or any(not (src / name / "vendor/autoload.php").is_file() for name in ("laravel", "symfony")):
            raise self.blocked("Use --web-fixtures with the output of tests/web-frameworks/prepare.sh")
        if not dst.exists():
            for name in ("laravel", "symfony"):
                shutil.copytree(src / name, dst / name)
        return dst

    def linux_plugins(self):
        packages = sorted(self.public.intersection(runpy.run_path(str(HERE / "linux-actions.py"))["PACKAGES"]))
        if packages:
            self.test("actions", "Standalone operations, isolated command providers and real X11 clipboard",
                      PYTHON, HERE / "linux-actions.py", self.cli, self.out / "actions",
                      *(arg for name in packages for arg in ("--package", name)), packages=packages, level="runtime/mock")
        for name, group, description, command in [
            ("biometrics", {"biometrics"}, "Local test reader, denial and timeout",
             [PYTHON, HERE / "biometrics.py", self.cli, "--timeout"]),
            ("storage", {"secure-storage"}, "Private Secret Service, restart and ID isolation",
             [PYTHON, HERE / "secure-storage.py", self.cli]),
            ("documents", {"files", "share", "screenshots", "haptics"}, "File picker, streams, share and unsupported operations",
             ["php", HERE / "linux-documents.php", "--build", self.out / "documents"]),
            ("portals", {"location", "screenshots"}, "Private portal service, cancellation, invalid replies and expiry",
             [PYTHON, HERE / "linux-portals.py", self.cli, self.out / "portals", "--timeout"]),
            ("nsh", NSH, "Standalone NSH features, controls, text entry and unavailable services",
             ["php", HERE / "gui.php", self.out / "nsh"]),
            *((name, {name}, "Visible effects and isolated providers: " + name,
               ["php", HERE / ("linux-" + name + ".php"), self.out / name]) for name in ("photos", "speech", "push")),
        ]:
            if group.intersection(self.public):
                settings = dict(SURFACE_PLUGINS_ONLY="1", SURFACE_TEST_PLUGIN_BUNDLE="1") if name == "nsh" else {}
                self.test(name, description, *command, packages=group, level="runtime/mock" if name in
                          ("biometrics", "portals", "speech", "push") else "runtime", **settings)
        for name in sorted(self.public.intersection({"admob", "nfc", "permissions", "haptics"})):
            def unsupported():
                raise self.na("No supported Linux operation in the platform matrix")
            self.case("linux-" + name, "analysis", "Platform applicability", unsupported, [name])

    def emulator(self, name, *command, small=False, picture=None, timeout=2400):
        options = {"SURFACE_ANDROID_TEST_WORK": str(self.work / ("avd-" + name)),
                   "SURFACE_ANDROID_TEST_ARTIFACTS": str(self.out / name)}
        if small:
            options["SURFACE_ANDROID_SMALL_DISPLAY"] = "1"
        if picture:
            options["SURFACE_ANDROID_CAMERA_IMAGE"] = str(picture)
        self.command(name, "bash", HERE / "run-android-emulator.sh", *command, timeout=timeout, **options)

    def native_apps(self, profile):
        apps = self.work / ("android-" + profile)
        driver = HERE / "android-native-suite.py"
        cases = runpy.run_path(str(driver))["CASES"]
        names = ["counter", "native", "todo", "accessibility", "window", "adaptive"]
        groups = {}
        if profile == "plugins":
            groups = {
                "device": {"device"}, "plugins": {"background-tasks", "ble", "device", "force-update", "nfc",
                                                  "screenshots", "shortcuts", "text-to-speech"},
                "intents": {"contacts", "calendar", "speech", "push", "photos"}, "providers": {"contacts", "calendar"},
                "checks": {"camera", "permissions", "biometrics", "location", "haptics", "qr-scanner", "share",
                           "native-maps", "force-update", "shortcuts", "background-tasks", "ble", "nfc"},
                "extensions": {"files", "haptics", "screenshots", "share"}, "storage": {"secure-storage"},
                "admob": {"admob"}, "biometrics": {"biometrics"}, "features": NSH,
                "actions": {"background-tasks", "ble", "camera", "clipboard", "force-update", "location", "native-maps",
                            "network", "nfc", "notifications", "permissions", "qr-scanner", "share", "shortcuts", "text-to-speech"},
                "scan": {"qr-scanner"}, "radio": {"ble"},
            }
            names = [name for name, group in groups.items() if group.intersection(self.public)]
            if self.public and not self.args.package:
                names.append("go")
        if not names:
            return
        wanted = sorted({cases[name][0] if name != "radio" else "radio" for name in names})
        prefix = "android-" + profile
        provider = self.work / (prefix + "-provider.apk")

        def build():
            if any("{provider}" in cases[name][2] for name in names if name in cases):
                self.command(prefix + "-provider", "bash", HERE / "android-provider/build.sh", provider)
            self.command(prefix + "-build", PYTHON, HERE / "android-apps.py", self.cli, apps,
                         *(arg for name in wanted for arg in ("--app", name)), timeout=720 * len(wanted))
            shutil.copyfile(apps / "results.json", self.out / (prefix + "-build.json"))
            self.session.current["manifestSha256"] = sha(apps / "results.json")
            if self.args.keep_apks:
                folder = self.out / (prefix + "-build")
                folder.mkdir()
                for path in [apps / "results.json", *apps.glob("*.apk"), *([provider] if provider.exists() else [])]:
                    shutil.copyfile(path, folder / path.name)
        if not self.case(prefix + "-build", "build", "Build and inspect " + ", ".join(wanted), build):
            return
        # The actions fixture changes radios, location providers and the TTS
        # service. Give the NSH keyboard and speech probes a fresh system.
        isolated = ("features", "actions", "scan")
        batches = [("main", [k for k in names if k != "radio" and k not in isolated])]
        batches.extend((case, [case]) for case in isolated if case in names)
        for label, batch in batches:
            if not batch:
                continue
            key = prefix + "-" + label

            def run():
                image = None
                if label == "scan":
                    image = self.work / "camera.png"
                    self.command("android-qr", PYTHON, HERE / "android-qr.py", image)
                self.emulator(key, "suite", PYTHON, driver, apps, self.out / key,
                              *(["--provider", provider] if provider.exists() else []),
                              *(arg for case in batch for arg in ("--case", case)),
                              small=label != "main", picture=image, timeout=480 * (len(batch) + 1))
            self.case(key, "emulator", "Observe " + ", ".join(batch) + " on the disposable AVD", run,
                      set().union(*(groups.get(case, set()) for case in batch)))
        if "radio" in names:
            self.case("android-ble", "emulator", "Discover a virtual peripheral, read and write GATT, disconnect",
                      lambda: self.emulator("android-ble", "ble", apps / "radio.apk"), ["ble"])

    def jvm(self):
        runner = HERE / "android-callbacks.py"
        packages = sorted(runpy.run_path(str(runner))["PACKAGES"])

        def run(name, group, script, test):
            for tool in ("javac", "java"):
                if not shutil.which(tool, path=self.session.env["PATH"]):
                    raise self.blocked("Missing test tool: " + tool)
            args = []
            if name == "jvm-plugins":
                sdk = self.env.get("ANDROID_HOME") or self.env.get("ANDROID_SDK_ROOT")
                if not sdk or not (Path(sdk) / "platforms/android-36/android.jar").is_file():
                    raise self.blocked("Set ANDROID_HOME to an SDK with platform 36")
                jar = self.args.android_json
                if not jar or not jar.is_file():
                    raise self.blocked("Supply the pinned --android-json JAR")
                zxing = self.session.sdk / "android/zxing-core-3.5.3.jar"
                if not zxing.is_file():
                    raise RuntimeError("Missing SDK ZXing dependency")
                args = [jar, "--sdk", sdk, "--zxing", zxing]
            project = self.work / name
            row = self.session.current
            row["installation"] = self.session.prepare(project, group)
            source = project / "vendor/surfacephp"
            inputs = [script, test, ROOT / "platform/android/SurfacePlugin.java"]
            for slug in group:
                files = sorted((source / slug / "android").rglob("*.java"))
                if not files:
                    raise RuntimeError("Missing installed Android sources: " + slug)
                inputs.extend(files)
            self.command(name, PYTHON, script, *args, "--source", source)
            log = (self.out / (name + ".log")).read_text()
            for path in inputs:
                if f"{path.name} {sha(path)}" not in log.splitlines():
                    raise RuntimeError("Unverified source: " + path.name)
            if name == "jvm-plugins":
                row.update(androidJsonSha256=sha(jar), zxingSha256=sha(zxing))
                row.update(jvm_counts(log, test.read_text()))
            elif "34 AdMob operations, exactly one completion each, no pending deadlines" in log:
                row.update(calls=34, completions=34)
            else:
                raise RuntimeError("Missing AdMob completion count")

        if self.public.intersection(packages):
            self.case("jvm-plugins", "unit/mock", "Provider errors, timeouts, cancellation, retry and host teardown",
                      lambda: run("jvm-plugins", packages, runner, HERE / "AndroidCallbacks.java"), packages)
        if "admob" in self.public:
            self.case("jvm-admob", "unit/mock", "AdMob callback ownership, invalid rewards, deadlines and shutdown",
                      lambda: run("jvm-admob", ["admob"], HERE / "admob-callbacks.py", HERE / "AdMobCallbacks.java"),
                      ["admob"])

    def android(self, profile):
        if profile in ("native", "plugins"):
            self.native_apps(profile)
        elif profile == "jvm":
            self.jvm()
        elif profile == "pairing":
            self.test(profile, "Three shipped launchers: QR, manual, reconnect, reload and protocol failure",
                      PYTHON, HERE / "android-pairing.py", self.cli, self.args.release / "android", self.out / profile,
                      level="emulator", timeout=2400)
        elif profile == "third-party":
            apps = self.work / "third-party"
            if self.test("third-build", "Generate a new plugin, validate, build standalone and preview",
                         PYTHON, HERE / "third-party.py", self.cli, apps, "--source", ROOT, level="build", timeout=950):
                shutil.copyfile(apps / "build.json", self.out / "third-build.json")
                self.case("third-ui", "emulator", "Echo Unicode through a standalone Android plugin",
                          lambda: self.emulator("third-ui", "suite", PYTHON, HERE / "android-native-suite.py",
                                                apps, self.out / "third-ui", "--case", "third"))
                self.test("third-preview", "Echo and denial through the preview client", PYTHON,
                          HERE / "android-pairing.py", self.cli, apps, self.out / "third-preview",
                          "--client", "third-dev", "--method", "manual", level="emulator", timeout=850)
        elif profile in ("web", "frameworks"):
            key = "android-" + profile
            apps = self.work / key
            names = ["webplain"] if profile == "web" else ["laravel", "symfony"]

            def run():
                extra = ["--fixtures", self.fixtures()] if profile == "frameworks" else []
                self.command(key + "-build", PYTHON, HERE / "android-web-apps.py", self.cli, apps, *extra,
                              *(arg for name in names for arg in ("--app", name)), timeout=720)
                receipt = self.out / (key + "-build.json")
                shutil.copyfile(apps / "results.json", receipt)
                self.session.current["manifestSha256"] = sha(receipt)
                self.emulator(key, "suite", "bash", HERE / "android-web-suite.sh", self.out / key,
                              *(f"{name}={apps / (name + '.apk')}" for name in names))
                cases = json.loads(receipt.read_bytes())["cases"]
                for name in names:
                    installed = json.loads((self.out / key / name / "installed.json").read_bytes())
                    if not installed["versionPinned"] or any(installed[field] != cases[name][field]
                            for field in ("apkSha256", "id", "versionName", "versionCode")):
                        raise RuntimeError("Wrong WebView installation: " + name)
            self.case(key, "emulator", "WebView builds, forms, navigation and shutdown: " + ", ".join(names), run)

    def apple(self):
        self.test("apple-privacy", "Usage strings selected by package capability", PYTHON,
                  HERE / "apple-privacy.py", "--php-sdk", self.session.sdk / "sdk", level="unit/mock")
        if "ios" in self.args.platform:
            self.test("ios-builder", "Builder from original and restored sources", PYTHON,
                      HERE / "ios-builder.py", level="build")
            def bridge():
                if not self.args.objc_prefix:
                    raise self.blocked("Supply --objc-prefix from tests/build-objc-mocks.py")
                path = self.out / "ios-bridge.json"
                self.command("ios-bridge", PYTHON, HERE / "apple-callbacks.py", "--bridge",
                             "--prefix", self.args.objc_prefix, "--report", path)
                self.session.current["reportSha256"] = sha(path)
            self.case("ios-bridge", "unit/mock", "Source iOS ABI: ownership, deadlines, invalid and duplicate replies", bridge)
        for target in sorted(TARGETS["apple"].intersection(self.args.platform)):
            tests = HERE / "apple-mocks"
            if target == "macos":
                tests /= "macos"
            packages = sorted(p.stem for p in tests.glob("*.m") if p.stem in self.public)
            name = target + "-callbacks"

            def run():
                if not self.args.objc_prefix:
                    raise self.blocked("Supply --objc-prefix from tests/build-objc-mocks.py")
                if not packages:
                    raise self.blocked("No callback fixture for the selected packages")
                # Use the actual sources installed by Composer from the selected
                # release, even when this checkout has changed since packaging.
                app = self.work / name
                self.session.current["installation"] = self.session.prepare(app, packages)
                self.command(name, PYTHON, HERE / "apple-callbacks.py", "--target", target,
                             "--prefix", self.args.objc_prefix, "--plugins", app / "vendor/surfacephp",
                             "--report", self.out / (name + ".json"),
                             *(arg for package in packages for arg in ("--package", package)))
                self.session.current["reportSha256"] = sha(self.out / (name + ".json"))
            self.case(name, "unit/mock", "Callbacks, errors, deadlines and retry on " + target, run, packages)

    def windows(self):
        work = self.work / "windows"
        if not self.test("windows-install", "PowerShell installation, corruption and recovery", "pwsh", "-NoProfile",
                         "-File", HERE / "windows-kit.ps1", "-Release", self.args.release, "-Work", work, level="build"):
            return
        if self.args.wine_php:
            def run():
                if not self.args.assets:
                    raise self.blocked("Supply --assets from tests/cross-plugins.py for Wine DLL checks")
                self.command("wine", PYTHON, HERE / "windows-wine.py", self.args.wine_php, self.out / "wine",
                             "--assets", self.args.assets, "--sdk", work / "SDK А", "--release", self.args.release,
                             "--portable", *(["--redist", self.args.wine_redist] if self.args.wine_redist else []),
                             timeout=2400)
            self.case("wine", "compatibility", "Wine: DLL ABI, Device, DPAPI and relocated standalone apps", run)

    def additional(self):
        def run():
            if not self.args.extra_suite.is_file():
                raise self.blocked("Missing --extra-suite")
            packages = sorted(self.selected - self.public)
            if not packages:
                raise self.blocked("No packages selected from the additional catalog")
            path = self.out / "additional/results.json"
            apple = []
            if TARGETS["apple"].intersection(self.args.platform):
                project = self.work / "additional-apple"
                self.session.current["installation"] = self.session.prepare(project, packages)
                apple = ["--installed", project / "vendor/surfacephp"]
                if self.args.objc_prefix:
                    apple += ["--objc-prefix", self.args.objc_prefix]
            failed = None
            try:
                self.command("additional", PYTHON, self.args.extra_suite, self.cli, self.args.catalog, path.parent,
                             *(arg for target in self.args.platform for arg in ("--platform", target)),
                             *apple,
                             *(arg for name in packages for arg in ("--package", name)), timeout=14400)
            except RuntimeError as error:
                if not path.is_file() or any(c.get("interrupted") for c in self.session.current["commands"]):
                    raise
                failed = error
            if not path.is_file():
                raise RuntimeError("Supplemental tests produced no report")
            cases = json.loads(path.read_bytes())["cases"]
            self.session.current["reportSha256"] = sha(path)
            counts = Counter(row["status"] for row in cases.values())
            self.session.current["counts"] = dict(counts)
            covered = {p for row in cases.values() for p in row["packages"]}
            if missing := set(packages) - covered:
                raise RuntimeError("Missing supplemental cases: " + ", ".join(sorted(missing)))
            if not cases or counts.keys() - {"PASS", "BLOCKED", "N/A"}:
                if failed:
                    raise failed
                raise RuntimeError("Supplemental tests did not pass")
            if counts["BLOCKED"]:
                raise self.blocked(next(row.get("reason") or name for name, row in cases.items()
                                        if row["status"] == "BLOCKED"))
            if failed:
                raise failed
            if not counts["PASS"]:
                raise self.na("No selected supplemental operation applies to these platforms")
        self.case("additional", "integration", "Selected supplemental test cases", run, self.selected - self.public)

    def execute(self):
        for name in self.args.profile:
            before = len(self.session.results)
            if name in ("apple", "windows", "additional"):
                getattr(self, name)()
            else:
                for target in sorted(TARGETS[name].intersection(self.args.platform)):
                    getattr(self, target)(name)
            if before == len(self.session.results):
                def missing():
                    raise self.blocked("No matching functional tests. Use --profile additional for additional catalogs.")
                self.case(name, "analysis", "At least one matching test", missing)


def jvm_counts(log, source):
    """Reject incomplete logs even if a child exits successfully."""
    names = re.findall(r'^\s*scenario\("([^"]+)"', source, re.M)
    passed = re.findall(r"^PASS (.+)$", log, re.M)
    totals = re.findall(r"^(\d+) calls, (\d+) completions, (\d+) failed scenarios$", log, re.M)
    if (not names or len(names) != len(set(names)) or passed != names or len(totals) != 1
            or re.search(r"^FAIL ", log, re.M)):
        raise RuntimeError("Incomplete JVM scenario list")
    calls, completions, failures = map(int, totals[0])
    if not calls or calls != completions or failures:
        raise RuntimeError("Lost or duplicate JVM completion")
    return {"calls": calls, "completions": completions, "scenarios": len(names)}
