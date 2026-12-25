#!/usr/bin/env python3
"""Build fresh Android test projects from an installed Linux SDK and its local catalog."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess as sp
import sys
import traceback
import zipfile

from android_build import settings, template_runtime, verify_badging, verify_dex, verify_runtime, version_code

ROOT = Path(__file__).resolve().parents[1]
EXAMPLES = ROOT / "examples"
TESTS = ROOT / "tests/runtime"
GO = ROOT / "apps/surface-go"
PROJECTS = {
    "counter": ("app", None, []),
    "device": ("device", EXAMPLES / "device", ["device"]),
    "native": ("nativeapi", EXAMPLES / "nsh-native.php", []),
    "todo": ("todo", EXAMPLES / "todo", []),
    "window": ("window", EXAMPLES / "window", []),
    "adaptive": ("adaptive", EXAMPLES / "adaptive", []),
    "plugins": ("plugins", TESTS / "android-plugins", [
        "background-tasks", "ble", "device", "force-update", "nfc", "screenshots", "shortcuts", "text-to-speech",
    ]),
    "intents": ("intents", TESTS / "android-intents", None),
    "features": ("features", TESTS / "android-features", [
        "editor", "rich-editor", "terminal", "charts", "math", "syntax-highlight", "emoji-picker",
        "push", "photos", "speech",
    ]),
    "actions": ("actions", TESTS / "android-actions", [
        "background-tasks", "ble", "camera", "clipboard", "force-update", "location", "native-maps",
        "network", "nfc", "notifications", "permissions", "qr-scanner", "share", "shortcuts", "text-to-speech",
    ]),
    "checks": ("checks", TESTS / "android-checks", None),
    "extensions": ("extensions", TESTS / "plugin-extensions", ["files", "haptics", "screenshots", "share"]),
    "storage": ("teststorage", TESTS / "secure-storage", ["secure-storage"]),
    "admob": ("demoannouncements", TESTS / "admob", ["admob"]),
    "biometrics": ("bioprobe", TESTS / "biometrics", ["biometrics"]),
    "radio": ("pluginsprobe", TESTS / "android-radio", None),
    "go": ("go", GO, None),
    "dev": ("client", None, ["qr-scanner", "force-update", "device"]),
    "custom": ("custom", None, ["qr-scanner", "force-update", "device", "dev-client"]),
}


def digest(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def expect(ok, message):
    if not ok:
        raise RuntimeError(message)


def inspect_apk(apk, project, name, env, required):
    tools = Path(env["ANDROID_HOME"]) / "build-tools/36.0.0"
    dump = sp.check_output([tools / "aapt", "dump", "badging", apk], text=True)
    version = verify_badging(dump, env)
    runtime = template_runtime(Path(env["SURFACE_SDK"]).parent / "android")
    version["compressedRuntimeSha256"] = verify_runtime(apk, runtime)
    if name in ("admob", "go"):
        manifest = sp.check_output([tools / "aapt", "dump", "xmltree", apk, "AndroidManifest.xml"], text=True)
        for marker in ("com.google.android.gms.ads.APPLICATION_ID", "ca-app-pub-3940256099942544~3347511713"):
            expect((marker in manifest) == (name == "admob"), "Incorrect AdMob demo metadata")
    installed = []
    if required:
        installed = json.loads((project / "vendor/composer/installed.json").read_bytes())["packages"]
        expect({p["name"] for p in installed} == set(required), "Unexpected Composer package list")
    plugins = [p["extra"]["surfacephp"] for p in installed if "surfacephp" in p.get("extra", {})]
    java = {p["plugin"]: p["android"]["class"] for p in plugins if "android" in p}
    native = {p["plugin"] for p in plugins if "plugin" in p and "android" not in p}
    with zipfile.ZipFile(apk) as archive:
        paths = set(archive.namelist())
        expect(len(paths) == len(archive.namelist()), "Duplicate APK entry")
        expect(json.loads(archive.read("assets/surface-plugins.json")) == java, "Unexpected Java registry")
        version["dexCount"] = verify_dex(archive, java.values(), scanner="qr_scanner" in java)
        for abi in ("arm64-v8a", "x86_64"):
            libs = {p.split("/")[-1] for p in paths if p.startswith(f"lib/{abi}/")}
            expected = {"libnsh.so", "libphp.so"} | {f"libsurface_plugin_{key}.so" for key in native}
            expect(libs == expected, f"Native libraries differ on {abi}: {libs ^ expected}")
        base = "assets/surface-app/"
        app = base + "app/project/"
        if name in ("custom", "dev"):
            expect(base + "app/dev.php" in paths and not any(p.startswith(app) for p in paths),
                   "Dev Client contains the project")
            launcher = (project / "vendor/surfacephp/dev-client" if name == "custom"
                        else Path(env["SURFACE_SDK"]).parent / "sdk") / "src/DevClient.php"
            expect(archive.read(base + "src/DevClient.php") == launcher.read_bytes(), "Wrong launcher")
            expect(("application-icon-" in dump) == (name == "custom"), "Incorrect Dev Client icon")
        else:
            expect(archive.read(app + "app.php") == (project / "app.php").read_bytes(), "Missing project entry")
        if name in ("checks", "plugins"):
            expected = archive.read(app + "vendor/surface-test-build.txt").decode().strip()
            expect(expected == str(version["versionCode"]), "Force Update test build differs from manifest")
        if name == "go":
            expect(len(java) == 22 and native == {"device"} and len(installed) == 33, "Wrong Go catalog")
            expect("application-icon-" in dump and f"versionCode='{env['SURFACE_ANDROID_VERSION_CODE']}'" in dump
                   and f"versionName='{env['SURFACE_ANDROID_VERSION_NAME']}'" in dump, "Wrong Go version or branding")
            expect(archive.read(app + "vendor/surface-version.txt").decode().strip() == env["SURFACE_ANDROID_VERSION_NAME"],
                   "Go's About screen and manifest differ")
        if name == "counter":
            perms = sp.check_output([tools / "aapt", "dump", "permissions", apk], text=True)
            tree = sp.check_output([tools / "aapt", "dump", "xmltree", apk, "AndroidManifest.xml"], text=True)
            expect(perms.count("uses-permission:") == 1 and "android.permission.INTERNET" in perms,
                   "Unused plugin permissions in plain app")
            expect("E: service " not in tree and not any("ZXing" in p for p in paths),
                   "Unused plugin service or dependency")
    return {"id": env["SURFACE_ANDROID_APP_ID"], **version, "apkSha256": digest(apk), "registry": java,
            "packages": {p["name"]: p["version"] for p in installed}, "native": sorted(native)}


def build(sdk, out, name, env):
    suffix, source, packages = PROJECTS[name]
    project = out / ("Проект " + name)
    apk = out / f"{name}.apk"
    expect(not apk.exists(), f"Choose a new output for {apk}")
    sdk_version = (sdk.parent / "sdk-version").read_text().strip()
    env = dict(env, SURFACE_ANDROID_APP_ID=f"dev.surfacephp.{suffix}", SURFACE_ANDROID_LABEL="Surface " + name.title())
    env.update(settings(sdk_version))
    sp.run([sdk, "new", project], cwd=out, env=env, check=True)
    if source:
        shutil.copyfile(source / "app.php" if source.is_dir() else source, project / "app.php")
    if name in ("actions", "admob", "biometrics"):
        shutil.copyfile(TESTS / "operations.php", project / "operations.php")
    if name == "admob":
        env.update(SURFACE_ADMOB_APP_ID="ca-app-pub-3940256099942544~3347511713")
    if packages is None:
        packages = [p for p in json.loads((source / "composer.json").read_bytes())["require"] if p.startswith("surfacephp/")]
    required = [p if "/" in p else "surfacephp/" + p for p in packages]
    if required:
        sp.run([sdk, "plugin", "add", *required], cwd=project, env=env, check=True)
    if name in ("checks", "plugins"):
        (project / "vendor/surface-test-build.txt").write_text(env["SURFACE_ANDROID_VERSION_CODE"] + "\n")
    if name == "storage":
        # An additional test-only plugin is installed via ordinary Composer.
        # Never edit the package under test, or include the fixture in Go.
        helper = "fixture/test-storage"
        shutil.copytree(TESTS / "keystore-fixture", out / "test-storage")
        meta = project / "composer.json"
        data = json.loads(meta.read_bytes())
        data["repositories"].insert(0, {"type": "path", "url": "../test-storage",
                                        "options": {"symlink": False, "reference": "config",
                                                    "versions": {helper: "1.0.0"}}})
        data["require"][helper] = "1.0.0"
        meta.write_text(json.dumps(data, indent=4) + "\n")
        composer = [sdk.parent / "php.bin", "-n", sdk.parent / "composer.phar"]
        sp.run([*composer, "update", helper, "--no-scripts", "--no-plugins", "--no-cache", "--no-audit"],
               cwd=project, env=dict(env, LD_LIBRARY_PATH=str(sdk.parent / "lib"), COMPOSER_ROOT_VERSION="dev-main"),
               check=True, timeout=120)
        required.append(helper)
    if name == "go":
        shutil.copyfile(GO / "Servers.php", project / "Servers.php")
        shutil.copytree(GO / "branding/android", project / "branding/android")
        version, code = sp.check_output([
            "bash", "-euc", 'root="$1"; project="$2"; source "$3"; echo "$version $code"',
            "version", ROOT, project, GO / "version.sh",
        ], cwd=out, env=env, text=True).split()
        expect(code == version_code(version), "Go and SDK Android version rules differ")
        env.update(SURFACE_ANDROID_GO="1", SURFACE_FULL_RUNTIME="1", SURFACE_ANDROID_LABEL="Surface Go",
                   SURFACE_ANDROID_VERSION_NAME=version, SURFACE_ANDROID_VERSION_CODE=code)
    elif name in ("dev", "custom"):
        env.update(SURFACE_ANDROID_LABEL="Probe")
        if name == "custom":
            installed = json.loads((project / "vendor/composer/installed.json").read_bytes())["packages"]
            launcher = next(p for p in installed if p["name"] == "surfacephp/dev-client")
            env.update(settings(launcher["version"]))
    sp.run([sdk, "check", project, "--platform", "android"], cwd=out, env=env, check=True)
    extra = ["--dev"] if name in ("dev", "custom") else []
    sp.run([sdk, "build", project, apk, "--platform", "android", *extra], cwd=out, env=env, check=True, timeout=480)
    return inspect_apk(apk, project, name, env, required)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("sdk", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--app", action="append", choices=PROJECTS)
    args = parser.parse_args()
    sdk, out = args.sdk.resolve(), args.output.absolute()
    expect((sdk.parent / "android/build-apk.sh").is_file(), "Missing Android template")
    os.umask(0o077)
    out.mkdir(parents=True)
    home = out / "home"
    home.mkdir()
    env = {k: v for k, v in os.environ.items() if k in (
        "ANDROID_HOME", "ANDROID_SDK_ROOT", "JAVA_HOME", "LANG", "PATH", "TMPDIR",
        "GRADLE", "GRADLE_USER_HOME", "SURFACE_GRADLE_OFFLINE", "SURFACE_LOCAL_RELEASE",
    )}
    env.update(HOME=str(home), XDG_CACHE_HOME=str(home / ".cache"), COMPOSER_HOME=str(home / "composer"),
               COMPOSER_DISABLE_NETWORK="1", SURFACE_SDK=str(sdk))
    results = {}
    for name in args.app or PROJECTS:
        print("Building", name, flush=True)
        try:
            results[name] = {"status": "PASS", **build(sdk, out, name, env)}
        except Exception as error:
            traceback.print_exc()
            results[name] = {"status": "FAIL", "error": str(error)}
        (out / "results.json").write_text(json.dumps(results, indent=2) + "\n")
        print(name, results[name]["status"], flush=True)
    return int(any(r["status"] != "PASS" for r in results.values()))


if __name__ == "__main__":
    sys.exit(main())
