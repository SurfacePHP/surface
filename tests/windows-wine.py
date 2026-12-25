#!/usr/bin/env python3
"""Run the Windows executables and ABI probes under Wine in an isolated, temporary profile."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import platform
import re
import secrets
import shutil
import subprocess as sp
import sys
import tempfile
import time


HERE = Path(__file__).resolve().parent
REDIST = "cc0ff0eb1dc3f5188ae6300faef32bf5beeba4bdd6e8e445a9184072096b713b"


def digest(file):
    with file.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def release_assets(sdk, release):
    """Use the exact DLLs selected by the installed SDK, including hosted MSVC builds."""
    manifest = sdk / "plugin-assets.json"
    if manifest.is_symlink() or not release.is_dir() or release.is_symlink():
        raise ValueError("Expected a Windows SDK and its unpacked release")
    pins = json.loads(manifest.read_bytes())
    if not isinstance(pins, dict) or len(pins) != 22:
        raise ValueError("Expected the complete public Windows companion set")
    files = {}
    for path, expected in pins.items():
        if not re.fullmatch(r"windows/x64/surface_plugin_[a-z0-9_]+\.dll", path):
            raise ValueError("Invalid Windows companion name")
        source = release / path.replace("/", "-")
        if source.is_symlink() or not source.is_file() or digest(source) != expected:
            raise ValueError("Missing or changed release library: " + path)
        files[Path(path).name] = (source, expected)
    if {p.name for p in release.glob("windows-x64-*.dll")} != {p.name for p, _ in files.values()}:
        raise ValueError("Unexpected Windows release libraries")
    return files


def runtime(redist, drive, env):
    """Use Microsoft's x64 VC runtime in this disposable Wine prefix only."""
    if digest(redist) != REDIST:
        raise ValueError("Expected Microsoft's VC_redist.x64.exe 14.44.35211.0")
    # The matching WinGet installer has two embedded cabinets. a12 in the
    # second cabinet is vcRuntimeMinimum_amd64/cab1.cab. Never run the EXE.
    data = redist.read_bytes()
    _, offset = [m.start() for m in re.finditer(b"MSCF\0\0\0\0", data)]
    length = int.from_bytes(data[offset + 8:offset + 12], "little")

    def extract(cabinet, member):
        return sp.check_output(["bsdtar", "-xOf", "-", member], input=cabinet, env=env, timeout=20)

    minimum = extract(data[offset:offset + length], "a12")
    libs = {}
    for name in ("vcruntime140", "vcruntime140_1", "msvcp140", "msvcp140_1", "msvcp140_2"):
        dest = drive / "windows/system32" / (name + ".dll")
        content = extract(minimum, name + ".dll_amd64")
        if not content.startswith(b"MZ") or dest.is_symlink() or not dest.resolve().is_relative_to(drive):
            raise ValueError("Unexpected VC runtime path or file")
        temp = dest.with_suffix(".tmp")
        temp.write_bytes(content)
        temp.replace(dest)
        libs[name] = digest(dest)
    env["WINEDLLOVERRIDES"] += ";" + ",".join(libs) + "=n"
    return {"version": "14.44.35211.0", "installerSha256": REDIST, "dlls": libs}


def run(args, tmp):
    auth = tmp / "Xauth"
    auth.touch(mode=0o600)
    number = next(n for n in range(110, 140) if not Path(f"/tmp/.X11-unix/X{n}").exists()
                  and not Path(f"/tmp/.X{n}-lock").exists())
    prefix = tmp / "wine"
    env = dict(PATH=os.environ["PATH"], LANG="C.UTF-8", DISPLAY=f":{number}", XAUTHORITY=str(auth),
               HOME=str(tmp), WINEPREFIX=str(prefix), WINEDEBUG="-all,err+module,err+seh",
               WINEDLLOVERRIDES="mscoree,mshtml,winemenubuilder.exe=d", XDG_DATA_HOME=str(tmp / "data"),
               XDG_CACHE_HOME=str(tmp / "cache"), XDG_CONFIG_HOME=str(tmp / "config"),
               XDG_RUNTIME_DIR=str(tmp / "run"), COMPOSER_DISABLE_NETWORK="1", COMPOSER_ROOT_VERSION="dev-main")
    (tmp / "run").mkdir(mode=0o700)
    sp.run(["xauth", "-f", auth, "source", "-"], input=f"add :{number} . {secrets.token_hex(16)}\n",
           text=True, env=env, check=True)
    report = {"host": platform.platform(), "level": "Wine compatibility layer", "commands": {},
              "wine": sp.check_output(["wine", "--version"], env=env, text=True).strip(),
              "runnerSha256": digest(Path(__file__)), "abiTestSha256": digest(HERE / "windows-dll.php")}
    cases = report["commands"]

    def check(name, command, expected=(), cwd=tmp, settings=None, timeout=60, reject=False):
        log = args.report / (name + ".log")
        item = cases[name] = {"command": list(map(str, command)), "expected": list(expected)}
        start = time.monotonic()
        with log.open("xb") as stream:
            try:
                proc = sp.run(command, cwd=cwd, env={**env, **(settings or {})}, stdin=sp.DEVNULL,
                              timeout=timeout, stdout=stream, stderr=sp.STDOUT)
                item["exit"] = proc.returncode
            except sp.TimeoutExpired:
                item["exit"] = None
        text = log.read_bytes().decode("utf-8", "replace")
        item["expectFailure"] = reject
        ok = (item["exit"] not in (None, 0) if reject else item["exit"] == 0) and all(s in text for s in expected)
        ok = ok and "PHP Startup:" not in text and "Fatal error:" not in text
        item.update(seconds=round(time.monotonic() - start, 2), status="PASS" if ok else "FAIL", logSha256=digest(log))
        (args.report / "results.json").write_text(json.dumps(report, indent=2) + "\n")
        print(name, item["status"], item["exit"], flush=True)
        return ok

    with (args.report / "x11.log").open("xb") as log:
        x = sp.Popen([os.getenv("SURFACE_TEST_XVFB", "Xvfb"), env["DISPLAY"], "-screen", "0", "1024x768x24",
                      "-auth", auth, "-nolisten", "tcp", "-noreset"], env=env, stdout=log, stderr=log)
    try:
        if not check("boot", ["wineboot", "--init"], timeout=90):
            raise RuntimeError("Wine initialization failed")
        drive = prefix / "drive_c"
        if args.redist:
            report["vcRuntime"] = runtime(args.redist, drive, env)
        folder = drive / "Test"
        folder.mkdir()
        dlls = folder / "libraries"
        dlls.mkdir()
        libs = report["libraries"] = {}
        if args.release_assets:
            for name, (source, expected) in release_assets(args.sdk, args.release).items():
                shutil.copyfile(source, dlls / name)
                libs[name] = digest(dlls / name)
                if libs[name] != expected:
                    raise ValueError("Release library changed during staging: " + name)
            report["releaseAssets"] = digest(args.sdk / "plugin-assets.json")
        for source in args.assets:
            metadata = json.loads((source / "results.json").read_bytes())["results"]
            for file in (source / "windows/x64").glob("*.dll"):
                lib = dlls / file.name
                key = "windows/" + file.stem.removeprefix("surface_plugin_").replace("_", "-")
                if lib.exists() or digest(file) != metadata[key]["librarySha256"]:
                    raise ValueError("Changed or duplicate DLL")
                shutil.copyfile(file, lib)
                libs[file.name] = digest(lib)
        if not libs:
            raise ValueError("No libraries")
        php = args.php.resolve()
        shutil.copyfile(php / "ext/php_ffi.dll", folder / "php_ffi.dll")
        shutil.copyfile(HERE / "windows-dll.php", folder / "windows-dll.php")
        sdk = drive / "Surface SDK"
        if args.sdk:
            shutil.copytree(args.sdk, sdk)
            if args.hosts:
                for old, new in [("surface", "surface-native"), ("surface-full", "surface-app"), ("surface-core", "surface-core")]:
                    shutil.copyfile(args.hosts / (old + ".exe"), sdk / (new + ".exe"))
                report["hostOverride"] = str(args.hosts)
        else:
            sdk.mkdir()
            for file in [php / "php.exe", *php.glob("*.dll")]:
                shutil.copyfile(file, sdk / file.name)
        p = r"C:\Surface SDK"
        exe = ["wine", p + r"\php.exe"]
        env.update(SURFACE_APP_ID="dev.surfacephp.testdll", WINEPATH=p, SURFACE_DATA_DIR=r"C:\Test\data",
                   SURFACE_WINE_TEST="1")
        (folder / "data").mkdir()
        check("php", [*exe, "-n", "-v"], ["PHP 8.5.12"], folder)
        extension = []
        expected = [f" PASS {h}" for h in libs.values()]
        if args.abi_extra:
            shutil.copyfile(args.abi_extra, folder / "abi-extra.php")
            report["abiExtra"] = digest(folder / "abi-extra.php")
            extension.append(r"C:\Test\abi-extra.php")
            expected.append("Additional ABI checks passed")
        check("abi", [*exe, "-n", "-d", r"extension=C:\Test\php_ffi.dll", "-d", "ffi.enable=1",
                      r"C:\Test\windows-dll.php", r"C:\Test\libraries", *extension],
              expected, folder, timeout=180)
        if args.sdk:
            version = (sdk / "sdk-version").read_text().strip()
            report["sdk"] = {f.name: digest(f) for f in sdk.glob("*.exe")}
            env.update(PHPRC=p + r"\php.ini", SURFACE_PHP_EXTENSION_DIR=p + r"\ext",
                       SURFACE_AUTOLOAD=p + r"\sdk\autoload.php", SURFACE_PLUGIN_DIR=r"C:\Test\libraries")
            check("modules", [*exe, "-m"], ["mbstring", "fileinfo", "intl", "openssl", "pdo_sqlite", "sodium", "zip"], folder)
            check("composer", [*exe, p + r"\composer.phar", "--version"], ["Composer version 2.11.3"], folder)
            for name, flag, marker in [("version", "--version", "SurfacePHP " + version), ("help", "--help", "plugin list")]:
                check(name, ["wine", "cmd.exe", "/d", "/c", "surface.cmd", flag], [marker], sdk)
            native = ["wine", p + r"\surface-native.exe"]
            check("nsh", [*native, "--nsh-api"], ["NavStack", "pluginAbi", "Screen.privacyShield"], folder)
            shutil.copyfile(HERE / "runtime/app.php", folder / "extensions.php")
            check("runtime", [*native, "--check", r"C:\Test\extensions.php"], ["Embedded PHP 8.5.12: SurfacePHP"], folder)
            check("counter", [*native, "--check", p + r"\templates\app.php"], ["Count: 2"], folder)
            if args.release:
                kit = drive / "Local Kit"
                kit.mkdir()
                for asset in args.release.glob("windows-x64-*.dll"):
                    shutil.copyfile(asset, kit / asset.name)
                shutil.copytree(args.release / "catalog", kit / "catalog")
                env.update(SURFACE_LOCAL_RELEASE=r"C:\Local Kit")
                shell = ["wine", "cmd.exe", "/d", "/c", "surface.cmd"]
                examples = []
                if args.portable:
                    name = "Demo Ω"
                    if check("unicode-new", [*shell, "new", "C:\\" + name], ["Created"], sdk):
                        if not (drive / name / "app.php").is_file():
                            cases["unicode-new"].update(status="FAIL", reason="Windows project name was changed")
                        else:
                            check("unicode-check", [*shell, "check", "C:\\" + name], ["Count: 2"], sdk)
                if args.portable and check("new", [*shell, "new", r"C:\Counter"], ["Created"], sdk):
                    check("new-again", [*shell, "new", r"C:\Counter"], ["already exists"], sdk, reject=True)
                    check("check", [*shell, "check", r"C:\Counter"], ["Count: 2"], sdk)
                    if check("build", [*shell, "build", r"C:\Counter", r"C:\Plain"], ["Native app installed"], sdk):
                        examples.append(("Plain", "Count: 2", "surface-core.exe", []))
                        check("build-again", [*shell, "build", r"C:\Counter", r"C:\Plain"],
                              ["new directory"], sdk, reject=True)
                        check("build-inside", [*shell, "build", r"C:\Counter", r"C:\Counter\export"],
                              ["outside the project"], sdk, reject=True)
                        check("sign-invalid", [*shell, "build", r"C:\Counter", r"C:\Signed", "--release"],
                              ["SURFACE_WINDOWS_CERT_THUMBPRINT"], sdk, reject=True)
                        check("build-platform", [*shell, "build", r"C:\Counter", r"C:\Wrong", "--platform", "other"],
                              ["Expected windows"], sdk, reject=True)
                        if any((drive / path).exists() for path in ("Counter/export", "Signed", "Wrong")):
                            raise ValueError("Incomplete installation after failed build")
                    (drive / "Counter").rename(drive / "MovedCounter")
                project = drive / "Example"
                shutil.copytree(sdk / "templates", project)
                check("catalog", [*exe, p + r"\local-plugins.php", "list"], ["surfacephp/device " + version], project)
                ok = check("install", [*exe, p + r"\local-plugins.php", "add", "device"], ["Local packages installed: 1"], project)
                if ok:
                    check("selection", [*exe, p + r"\plugins.php", "stage", r"C:\Example", "windows/x64",
                                        r"C:\Test\selected", p + r"\plugins"], cwd=project)
                    device = folder / "selected/surface_plugin_device.dll"
                    if not device.exists() or digest(device) != libs[device.name]:
                        raise ValueError("Wrong library selection")
                    (project / "app.php").write_text("""<?php
require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
$info = Surface\\Device\\Device::info();
Surface\\App::run(new Surface\\Text('result', 'Device: ' . $info['platform'] . '/' . $info['architecture']));
""")
                    check("device", [*native, "--check", r"C:\Example\app.php"], ["Device: windows/x86_64"], project,
                          settings={"SURFACE_PLUGIN_DIR": r"C:\Test\selected"})
                    if args.portable:
                        (project / ".env.local").write_text("SYNTHETIC=omit\n")
                        if check("build-device", [*shell, "build", r"C:\Example", r"C:\Device", "--platform", "windows"],
                                 ["Native app installed"], sdk, settings={"SURFACE_FULL_RUNTIME": "1"}):
                            examples.append(("Device", "Device: windows/x86_64", "surface-app.exe", [device.name]))
                    check("remove", [*exe, p + r"\local-plugins.php", "remove", "device"], ["Local packages installed: 0"], project)
                    if args.portable and "surface_plugin_secure_storage.dll" in libs:
                        shutil.copyfile(HERE / "runtime/secure-storage/app.php", project / "app.php")
                        check("storage-install", [*exe, p + r"\local-plugins.php", "add", "secure-storage"],
                              ["Local packages installed: 1"], project)
                        if check("build-storage", [*shell, "build", r"C:\Example", r"C:\Storage"],
                                  ["Native app installed"], sdk, settings={"SURFACE_APP_ID": "dev.surfacephp.teststorage"}):
                            examples.append(("Storage", "Storage result:", "surface-core.exe", ["surface_plugin_secure_storage.dll"]))
                if args.example:
                    metadata = args.example / "scenario.json"
                    custom = json.loads(metadata.read_bytes())
                    slugs = custom["packages"]
                    steps = custom["actions"]
                    if (not slugs or len(set(slugs)) != len(slugs) or not steps
                            or not all(re.fullmatch("[a-z][a-z0-9-]+", slug) for slug in slugs)
                            or not all(re.fullmatch("[A-Za-z0-9]+", action) for action in steps)):
                        raise ValueError("Expected explicit package names and probe actions")
                    report["example"] = {"scenario": digest(metadata), "app": digest(args.example / "app.php"),
                                         "operations": digest(HERE / "runtime/operations.php")}
                    settings = {"SURFACE_APP_ID": "dev.surfacephp.testexample"}
                    if args.additional:
                        extra = drive / "Additional Packages"
                        shutil.copytree(args.additional, extra)
                        report["example"]["catalog"] = digest(extra / "catalog.json")
                        settings.update(SURFACE_PLUGIN_CATALOG=r"C:\Additional Packages",
                                        SURFACE_PLUGIN_CATALOG_SHA256=report["example"]["catalog"])
                    if check("new-example", [*shell, "new", r"C:\Custom"], ["Created"], sdk):
                        target = drive / "Custom"
                        shutil.copyfile(args.example / "app.php", target / "app.php")
                        shutil.copyfile(HERE / "runtime/operations.php", target / "operations.php")
                        launcher = ["wine", "cmd.exe", "/d", "/c", p + r"\surface.cmd"]
                        installed = check("install-example", [*launcher, "plugin", "add", *slugs],
                                          ["Local packages installed: " + str(len(slugs))], target, settings)
                        if installed:
                            manifest = json.loads((target / "vendor/composer/installed.json").read_bytes())["packages"]
                            resolved = {package["name"]: package["version"] for package in manifest}
                            if resolved != {"surfacephp/" + slug: version for slug in slugs}:
                                raise ValueError("Unexpected package versions")
                            report["example"]["packages"] = resolved
                            selected = sorted("surface_plugin_" + slug.replace("-", "_") + ".dll" for slug in slugs
                                              if "surface_plugin_" + slug.replace("-", "_") + ".dll" in libs)
                            check("check-example", [*shell, "check", r"C:\Custom"], ["Ready"], sdk, settings)
                            if check("build-example", [*shell, "build", r"C:\Custom", r"C:\Additional"],
                                     ["Native app installed"], sdk, settings):
                                examples.append(("Additional", "", "surface-core.exe", selected))
                if args.portable:
                    # Only delete copies inside the disposable Wine prefix.
                    for tree in (project, sdk, kit, drive / "MovedCounter", folder / "selected", dlls,
                                 drive / "Custom", drive / "Additional Packages"):
                        if tree.is_dir():
                            shutil.rmtree(tree)
                    for key in ("SURFACE_AUTOLOAD", "SURFACE_PLUGIN_DIR", "PHPRC", "SURFACE_PHP_EXTENSION_DIR",
                                "SURFACE_LOCAL_RELEASE", "SURFACE_APP_ID", "SURFACE_DATA_DIR", "WINEPATH"):
                        env.pop(key, None)
                    for bundle, marker, host, plugins in examples:
                        standalone = drive / bundle
                        if (digest(standalone / "app.exe") != report["sdk"][host]
                                or sorted(f.name for f in (standalone / "app-plugins").iterdir()) != plugins
                                or any((standalone / "app" / rel).exists() for rel in (".env.local", ".surface"))
                                or any(digest(standalone / "app-plugins" / name) != libs[name] for name in plugins)):
                            raise ValueError("Wrong standalone contents: " + bundle)
                        standalone.rename(drive / ("Standalone " + bundle))
                        moved = drive / ("Standalone " + bundle)
                        if bundle == "Additional":
                            if digest(moved / "app/app.php") != report["example"]["app"]:
                                raise ValueError("Unexpected portable application")
                            for index, action in enumerate(steps):
                                check(f"example-{index}-{action}", ["wine", r"C:\Standalone Additional\app.exe", "--check"],
                                      [action + " verified"], folder, {"SURFACE_OPERATION_PROBE": action})
                        elif bundle == "Storage":
                            app_id = moved / "app-id"
                            identity = app_id.read_text().strip()
                            if identity != "dev.surfacephp.teststorage":
                                raise ValueError("Build did not preserve application ID")
                            for i, (op, response, other) in enumerate([
                                ("create", "Created", False), ("absent", "Isolated", True),
                                ("remove", "Removed", False), ("absent", "Isolated", False)
                            ]):
                                app_id.write_text(identity + (".other" if other else "") + "\n")
                                check(f"storage-{i}-{op}", ["wine", r"C:\Standalone Storage\app.exe", "--check"],
                                      [marker + " " + response], folder, {"SURFACE_STORAGE_PROBE": op})
                        else:
                            check("portable-" + bundle, ["wine", f"C:\\Standalone {bundle}\\app.exe", "--check"], [marker], folder)
                            check("cmd-" + bundle, ["wine", "cmd.exe", "/d", "/c", "run.cmd", "--check"], [marker], moved)
                            shutil.copyfile(HERE / "runtime/app.php", moved / "app/app.php")
                            check("extensions-" + bundle, ["wine", f"C:\\Standalone {bundle}\\app.exe", "--check"],
                                  ["Embedded PHP 8.5.12: SurfacePHP"], folder)
                        (moved / "app/app.php").rename(moved / "app/renamed.php")
                        check("broken-" + bundle, ["wine", f"C:\\Standalone {bundle}\\app.exe", "--check"],
                              ["package is incomplete"], folder, reject=True)
                    if len(examples) != 2 + int("surface_plugin_secure_storage.dll" in libs) + int(bool(args.example)):
                        return 1
        return int(any(t["status"] != "PASS" for t in cases.values()))
    finally:
        if prefix.is_dir():
            sp.run(["wineserver", "-k"], env=env, timeout=15)
            sp.run(["wineserver", "-w"], env=env, timeout=30)
        x.terminate()
        x.wait(timeout=8)


if __name__ == "__main__":
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("php", type=Path, help="Verified PHP 8.5.12 NTS runtime folder")
    ap.add_argument("report", type=Path)
    ap.add_argument("--assets", action="append", default=[], type=Path, help="Output of cross-plugins.py")
    ap.add_argument("--release-assets", action="store_true", help="Verify and use the SDK's own 22 Windows DLLs")
    ap.add_argument("--abi-extra", type=Path, help="Trusted local PHP checks for optional DLLs in the disposable prefix")
    ap.add_argument("--sdk", type=Path, help="Clean installation of the Windows SDK")
    ap.add_argument("--hosts", type=Path, help="Check updated development hosts in the disposable SDK copy")
    ap.add_argument("--release", type=Path, help="Matching release with public DLLs and catalog")
    ap.add_argument("--example", type=Path, help="Trusted probe folder containing app.php and scenario.json")
    ap.add_argument("--additional", type=Path, help="Explicit second local catalog for --example")
    ap.add_argument("--portable", action="store_true", help="Build, relocate and run both standalone Windows profiles")
    ap.add_argument("--redist", type=Path, help="Local Microsoft.VCRedist.2015+.x64 14.44.35211.0 installer")
    opts = ap.parse_args()
    if not opts.assets and not opts.release_assets:
        ap.error("Supply --assets or --release-assets")
    if opts.release_assets and (not opts.sdk or not opts.release):
        ap.error("--release-assets needs --sdk and --release")
    if opts.portable and (not opts.sdk or not opts.release):
        ap.error("--portable needs --sdk and --release")
    if opts.example and not opts.portable or opts.additional and not opts.example:
        ap.error("--additional needs --example; --example needs --portable")
    os.umask(0o077)
    opts.report.mkdir(parents=True)
    with tempfile.TemporaryDirectory(prefix="surface-wine-") as directory:
        sys.exit(run(opts, Path(directory)))
