#!/usr/bin/env python3
"""Run the Objective-C plugin implementations with an inert provider and a manual clock."""
import argparse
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


TESTS = Path(__file__).resolve().parent
ROOT = TESTS.parent
MOCKS = TESTS / "apple-mocks"


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def compile_flags(args, env):
    if sys.platform == "darwin":
        return ["-framework", "Foundation"]
    if not args.prefix or not (args.prefix / "lib/libgnustep-base.so").is_file():
        raise RuntimeError("Run tests/build-objc-mocks.py and supply --prefix WORK/prefix")
    prefix = args.prefix.resolve()
    env.update(LD_LIBRARY_PATH=f"{prefix}/lib", GNUSTEP_CONFIG_FILE=f"{prefix}/etc/GNUstep.conf")
    linker = "lld" if shutil.which("ld.lld") else "gold"
    return ["-fobjc-runtime=gnustep-2.0", "-fconstant-string-class=NSConstantString", "-fobjc-exceptions",
            "-fexceptions", "-pthread", "-DGNUSTEP=1", "-isystem", prefix / "include",
            f"-fuse-ld={linker}", f"-L{prefix}/lib", "-lgnustep-base", "-lobjc", "-lm"]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--prefix", type=Path, help="Local GNUstep 2.0 ABI test prefix on Linux")
    parser.add_argument("--package", action="append", help="Run a single plugin, repeat for several")
    parser.add_argument("--target", choices=["ios", "macos"], default="ios", help="Plugin source to exercise")
    parser.add_argument("--bridge", action="store_true", help="Exercise the common iOS C ABI instead of individual packages")
    parser.add_argument("--plugins", type=Path, default=ROOT / "plugins", help="Trusted plugin source directory")
    parser.add_argument("--tests", type=Path, default=MOCKS, help="Trusted directory with Objective-C tests")
    parser.add_argument("--report", type=Path, help="New JSON file to write")
    args = parser.parse_args()
    os.umask(0o077)
    if args.report and (args.report.exists() or args.report.is_symlink()):
        parser.error("Choose a new report file")
    desktop = args.target == "macos"
    if args.bridge and (desktop or args.package):
        parser.error("--bridge runs the iOS host checks separately")
    cases = args.tests / "macos" if desktop else args.tests
    if args.bridge:
        cases = MOCKS / "core"
    suites = sorted(set(args.package or [p.stem for p in cases.glob("*.m") if p.name != "main.m"]))
    if not suites or any(not re.fullmatch("[a-z][a-z0-9-]+", name) for name in suites):
        parser.error("Choose one or more Objective-C test cases")
    checks = {}
    report = {"level": "unit/mock", "host": platform.platform(), "command": sys.argv, "target": args.target,
              "compiler": sp.check_output(["clang", "--version"], text=True).splitlines()[0],
              "runner": digest(Path(__file__)), "cases": checks,
              "bridge": digest(ROOT / "platform/apple/plugins/SurfaceApplePlugin.h"),
              "harness": digest(MOCKS / "main.m"),
              "headers": {str(p.relative_to(MOCKS)): digest(p) for p in sorted(MOCKS.rglob("*.h"))}}
    if args.tests.resolve() != MOCKS:
        report["testHeaders"] = {str(p.relative_to(args.tests)): digest(p) for p in sorted(args.tests.rglob("*.h"))}
    print(report["compiler"], flush=True)
    with tempfile.TemporaryDirectory(prefix="surface-objc-") as tmp:
        folder = Path(tmp)
        env = dict(PATH=os.environ["PATH"], HOME=tmp, TMPDIR=tmp, LANG="C.UTF-8", MAGICK_THREAD_LIMIT="1")
        flags = compile_flags(args, env)
        if sys.platform != "darwin":
            (folder / "TargetConditionals.h").write_text(
                f"#define TARGET_OS_IOS {int(not desktop)}\n#define TARGET_OS_OSX {int(desktop)}\n"
                "#define TARGET_OS_SIMULATOR 0\n")
        if desktop:
            flags.append("-DSURFACE_TEST_MACOS=1")
        for name in suites:
            source = args.plugins.resolve() / name / ("native/macos/plugin.m" if desktop else "native/apple-mobile/Plugin.m")
            if args.bridge:
                source = ROOT / "platform/apple/plugins/SurfaceApplePlugin.m"
            suite = cases.resolve() / (name + ".m")
            check = checks[name] = {"status": "FAIL", "source": digest(source), "suite": digest(suite),
                                    "includes": {str(p.relative_to(source.parent.parent)): digest(p)
                                                 for base in (source.parent, source.parent.parent)
                                                 for p in sorted(base.glob("*.h"))}}
            if desktop and (args.tests / suite.name).is_file():
                check["mobileSuite"] = digest(args.tests / suite.name)
            print(name, check["source"], flush=True)
            try:
                # Compile the original source in a fresh executable per plugin, with
                # direct access to its completion, before the ABI deduplication layer.
                binary = folder / name
                defines = ["-DSURFACE_TEST_DOCUMENTS=1"] if name == "files" else []
                setup = args.tests.resolve() / (name + ".h")
                if setup.is_file():
                    defines.append(f'-DTEST_SETUP="{setup}"')
                libraries = []
                if "<sqlite3.h>" in source.read_text():
                    libraries.append("-lsqlite3")
                if args.bridge:
                    defines.append("-DSURFACE_TEST_BRIDGE=1")
                if name in ("qr-scanner", "share", "device", "shortcuts", "text-to-speech",
                            "native-maps", "screenshots", "admob"):
                    defines.append("-DSURFACE_TEST_" + name.replace("-", "_").upper() + "=1")
                if desktop and "surface_plugin_shutdown(" in source.read_text():
                    defines.append("-DSURFACE_TEST_SHUTDOWN=1")
                if name == "camera":
                    defines.append("-DSURFACE_TEST_CAMERA=1")
                    # Provide the inert encoder with known decodable bytes. The
                    # plugin still selects the dimensions and writes the file.
                    check["fixtures"] = {}
                    for size in ("640x320", "1024x512", "2048x1024"):
                        path = folder / (size + ".fixture")
                        sp.run(["magick", "-size", size, "gradient:black-white", "-strip", "jpeg:" + str(path)],
                               env=env, check=True, timeout=10)
                        dimensions = sp.check_output(["magick", path, "-format", "%m %wx%h", "info:"], env=env,
                                                     timeout=10, text=True)
                        if dimensions != "JPEG " + size:
                            raise RuntimeError("Unexpected photo fixture format")
                        check["fixtures"][size] = digest(path)
                if name == "screenshots":
                    path = folder / "capture.fixture"
                    sp.run(["magick", "-size", "360x760", "gradient:black-white", "-strip", "png:" + str(path)],
                           env=env, check=True, timeout=10)
                    if sp.check_output(["magick", path, "-format", "%m %wx%h", "info:"],
                                       env=env, timeout=10, text=True) != "PNG 360x760":
                        raise RuntimeError("Unexpected capture fixture format")
                    check["fixtures"] = {path.name: digest(path)}
                cmd = ["clang", "-fobjc-arc", "-fblocks", "-Wall", "-Wextra", "-Wno-unused-parameter", *defines,
                       "-Werror=implicit-function-declaration", "-Werror=return-type", "-g", "-O1",
                       "-I", folder, "-I", args.tests.resolve(), "-I", MOCKS, "-I", ROOT / "platform/apple/plugins",
                       f'-DPLUGIN_SOURCE="{source}"', f'-DTEST_SOURCE="{suite}"', MOCKS / "main.m",
                       *flags, *libraries, "-o", binary]
                sp.run(cmd, env=env, cwd=folder, check=True, timeout=60)
                variants = ("default", "registration-denied") if name == "background-tasks" else ("default",)
                check["output"] = ""
                for variant in variants:
                    result = sp.run([binary], env=dict(env, SURFACE_TEST_VARIANT=variant), cwd=folder, timeout=25,
                                    text=True, stdout=sp.PIPE, stderr=sp.STDOUT)
                    print(result.stdout, end="", flush=True)
                    check["exit"] = result.returncode
                    check["output"] += result.stdout
                    if result.returncode or not re.search(r"^PASS [1-9]\d* calls, [1-9]\d* assertions$", result.stdout, re.M):
                        break
                else:
                    check["status"] = "PASS"
            except (sp.SubprocessError, OSError) as exc:
                print(name, str(exc), file=sys.stderr)
                check["error"] = str(exc)
    if args.report:
        args.report.parent.mkdir(parents=True, exist_ok=True)
        with args.report.open("x") as out:
            json.dump(report, out, ensure_ascii=False, indent=2)
            out.write("\n")
    return int(any(v["status"] != "PASS" for v in checks.values()))


if __name__ == "__main__":
    sys.exit(main())
