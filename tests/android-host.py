#!/usr/bin/env python3
"""Compare the plugin-free Android build, its exported template and the source PHP and native runtimes."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess as sp
import tempfile
import zipfile

from android_build import RUNTIME_LIBRARIES, settings, template_runtime, verify_badging, verify_dex, verify_runtime


ROOT = Path(__file__).resolve().parents[1]
TARGETS = {"arm64-v8a": "aarch64-linux-android", "x86_64": "x86_64-linux-android"}


def check(ok, reason):
    if not ok:
        raise ValueError(reason)


def sha(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def member(archive, name):
    with archive.open(name) as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def compare_sources(archive, source):
    base = "assets/surface-app/"
    files = {"autoload.php", "composer.json", "composer.lock"}
    files.update(p.relative_to(source).as_posix() for p in (source / "src").rglob("*") if p.is_file())
    files -= {"src/Container.php", "src/ContainerException.php", "src/ContainerNotFoundException.php"}
    actual = {name.removeprefix(base) for name in archive.namelist() if name.startswith(base + "src/")}
    expected = {name for name in files if name.startswith("src/")}
    check(expected == actual and {"src/PreviewConnection.php", "src/App.php"} <= expected,
          "Different PHP SDK inventory")
    digests = {}
    for relative in sorted(files):
        path = source / relative
        check(not path.is_symlink() and member(archive, base + relative) == sha(path), "Stale PHP: " + relative)
        digests[relative] = sha(path)
    return digests


def verify_host(apk, folder, source, compiled):
    version = json.loads((source / "scripts/component-versions.json").read_bytes())["sdk"]
    sdk = Path(os.getenv("ANDROID_SDK_ROOT") or os.environ["ANDROID_HOME"])
    tools = sdk / "build-tools/36.0.0"
    package = "dev.surfacephp.app"
    dump = sp.check_output([tools / "aapt", "dump", "badging", apk], text=True)
    manifest = verify_badging(dump, dict(settings(version), SURFACE_ANDROID_APP_ID=package))
    sp.run([tools / "apksigner", "verify", apk], check=True, timeout=90)
    sp.run([tools / "zipalign", "-c", "4", apk], check=True, timeout=30)
    result = dict(id=package, **manifest, apkSha256=sha(apk), testSha256=sha(Path(__file__)),
                  libraryChecksSha256=sha(ROOT / "tests/android_build.py"), level="build",
                  runtimeArchiveSha256=sha(folder / "runtime.zip"), apiJarSha256=sha(folder / "host-api.jar"))
    expected = template_runtime(folder)
    check(expected, "Expected the precompressed runtime")
    result["compressedRuntimeSha256"] = verify_runtime(apk, expected)
    with zipfile.ZipFile(folder / "host-api.jar") as api:
        classes = [n for n in api.namelist() if not n.endswith("/")]
        check(sorted(classes) == ["dev/surfacephp/app/SurfacePlugin" + tail + ".class"
                                  for tail in ("$WindowProtection", "")], "Unexpected compile-only classes")
        check(api.testzip() is None, "Corrupt host API")
    check(sha(folder / "SurfacePlugin.java") == sha(source / "platform/android/SurfacePlugin.java"),
          "Changed Android API source")
    with zipfile.ZipFile(apk) as z:
        names = z.namelist()
        check(len(names) == len(set(names)) and sorted(n for n in names if n.startswith("lib/"))
              == sorted(RUNTIME_LIBRARIES), "Unexpected native contents")
        check(z.read("assets/surface-runtime-features").strip() == b"full"
              and json.loads(z.read("assets/surface-plugins.json")) == {}, "Expected the full, plugin-free host")
        result["sources"] = compare_sources(z, source)
        result["dexCount"] = verify_dex(z, ["dev.surfacephp.app.SurfaceActivity"], scanner=False)
        result["dex"] = {n: member(z, n) for n in names if re.fullmatch(r"classes\d*\.dex", n)}
        result["libraries"] = {n: member(z, n) for n in RUNTIME_LIBRARIES}
        for name in ("assets/surface-runtime-features", "assets/PHP-LICENSE", "assets/NSH-LICENSE",
                     "assets/SurfacePHP-LICENSE", *result["dex"]):
            check(sha(folder / name) == member(z, name), "Template differs: " + name)
    check(result["libraries"] == json.loads((folder / "runtime.json").read_bytes())["libraries"],
          "Different runtime index")
    if compiled:
        strip = Path(os.environ["ANDROID_NDK_HOME"]) / "toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-strip"
        cargo = Path(os.getenv("CARGO_TARGET_DIR", ROOT / "target"))
        php = Path(os.getenv("SURFACE_ANDROID_PHP_ROOT", ROOT / ".surface/android/php-8.5.12"))
        result["buildInputs"] = {}
        with tempfile.TemporaryDirectory() as tmp:
            for abi, target in TARGETS.items():
                for lib, binary in (("libphp.so", php / abi / "install/lib/libphp.so"),
                                    ("libnsh.so", cargo / target / "release/libsurface.so")):
                    name = f"lib/{abi}/{lib}"
                    output = Path(tmp) / lib
                    sp.run([strip, "--strip-unneeded", "-o", output, binary], check=True, timeout=90)
                    check(result["libraries"][name] == sha(output), "Different compiled library: " + name)
                    result["buildInputs"][name] = sha(binary)
                    output.unlink()
    return result


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("apk", type=Path)
    parser.add_argument("template", type=Path)
    parser.add_argument("--source", type=Path, default=ROOT)
    parser.add_argument("--build-outputs", action="store_true", help="Also verify the original Cargo and PHP binaries")
    parser.add_argument("--report", type=Path, required=True)
    args = parser.parse_args()
    report = verify_host(args.apk, args.template, args.source, args.build_outputs)
    with args.report.open("x") as out:
        json.dump(report, out, indent=2)
        out.write("\n")
    print("Verified", report["versionName"], report["versionCode"], len(report["sources"]), "PHP files;",
          report["dexCount"], "DEX;", len(report["libraries"]), "ELFs;", len(report.get("buildInputs", {})),
          "compiler outputs; report SHA-256:", sha(args.report))
