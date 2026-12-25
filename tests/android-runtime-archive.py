#!/usr/bin/env python3
"""Verify Android runtime reuse, optionally timing the append step on a real template APK."""
import argparse
import json
import os
from pathlib import Path
import resource
import shutil
import statistics
import subprocess as sp
import tempfile
import time
import zipfile

from android_build import RUNTIME_LIBRARIES, compressed_member


ANDROID = Path(__file__).resolve().parents[1] / "platform/android"
LIBS = RUNTIME_LIBRARIES


def check(ok, reason):
    if not ok:
        raise RuntimeError(reason)


def run(*cmd, reject=None):
    result = sp.run(cmd, stdout=sp.PIPE, stderr=sp.STDOUT, text=True, timeout=240)
    check((result.returncode != 0 and reject in result.stdout) if reject else result.returncode == 0,
          f"{cmd[0]} exit {result.returncode}, expected {reject or 'success'}: {result.stdout[-500:]}")


def compressed(archive, name):
    with zipfile.ZipFile(archive) as z, archive.open("rb") as stream:
        return compressed_member(stream, z.getinfo(name))


def test(args, work):
    sdk = Path(os.environ.get("ANDROID_SDK_ROOT") or os.environ["ANDROID_HOME"])
    aapt = sdk / "build-tools/36.0.0/aapt"
    payload = ANDROID / "apk-payload.php"
    apk = args.source_apk
    if not apk:
        apk = work / "template.apk"
        with zipfile.ZipFile(apk, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=1) as z:
            for name in LIBS:
                z.writestr(name, name.encode() * 15000)
            z.writestr("classes.dex", b"test dex")
            z.writestr("assets/app/absent.txt", b"template-only")
            z.writestr("META-INF/TEMPLATE.SF", b"template-only")
    expected = {name: compressed(apk, name) for name in LIBS}
    legacy, packed = work / "unpacked", work / "packed"
    for folder in (legacy, packed):
        folder.mkdir()
        extra = []
        if folder == packed:
            tool = packed / "surface-android-libraries"
            shutil.copy2(args.helper, tool)
            extra.append(tool)
        run(args.php, ANDROID / "export-template.php", apk, folder, "", ANDROID / "AndroidManifest.xml", *extra)
    archive = packed / "runtime.zip"
    with zipfile.ZipFile(archive) as z:
        check(sorted(z.namelist()) == sorted(LIBS) and not z.testzip() and not (packed / "lib").exists(), "Runtime set")
    for name in LIBS:
        check(compressed(archive, name) == expected[name], "Runtime recompressed on export")
    stage = work / "Project Ω"
    assets = stage / "assets"
    assets.mkdir(parents=True)
    (assets / "surface-plugins.json").write_text("{}")
    (assets / "user.txt").write_text("Unicode Ω")
    (stage / "AndroidManifest.xml").write_text(
        '<manifest xmlns:android="http://schemas.android.com/apk/res/android" package="dev.surfacephp.fixture">'
        '<uses-permission android:name="android.permission.INTERNET"/><application/></manifest>')
    base = work / "base.apk"
    output = stage / "unaligned.apk"
    run(aapt, "package", "-f", "-I", sdk / "platforms/android-36/android.jar", "-M", stage / "AndroidManifest.xml",
        "-A", assets, "-F", base)
    with zipfile.ZipFile(base, "a") as z:
        z.writestr("assets/UTF-8 Ω.png", b"stored", compress_type=zipfile.ZIP_STORED)
        z.writestr("assets/large.bin", b"test asset" * 1024, compress_type=zipfile.ZIP_DEFLATED, compresslevel=1)
    with zipfile.ZipFile(base) as z:
        project = {name: compressed(base, name) for name in z.namelist()}
    timings = {"unpacked": [], "packed": []}
    sizes = {}
    for i in range(args.repeat):
        for template in ((legacy, packed) if i % 2 == 0 else (packed, legacy)):
            if (stage / "lib").exists():
                shutil.rmtree(stage / "lib")
            if template == legacy:
                # Exclude the legacy staging copy from the timed interval.
                shutil.copytree(legacy / "lib", stage / "lib", copy_function=os.link)
            for abi in ("arm64-v8a", "x86_64"):
                lib = stage / "lib" / abi
                lib.mkdir(exist_ok=True, parents=True)
                (lib / "libsurface_plugin_fixture.so").write_bytes(b"separate library")
            shutil.copyfile(base, output)
            before = resource.getrusage(resource.RUSAGE_CHILDREN)
            start = time.monotonic()
            run(args.php, payload, "append", stage, template)
            seconds = time.monotonic() - start
            after = resource.getrusage(resource.RUSAGE_CHILDREN)
            cpu = after.ru_utime + after.ru_stime - before.ru_utime - before.ru_stime
            timings[template.name].append({"seconds": round(seconds, 4), "cpu": round(cpu, 4)})
            sizes[template.name] = output.stat().st_size
            run(args.php, payload, "verify", stage, template, output, aapt)
            with zipfile.ZipFile(output) as z:
                check(z.read("assets/UTF-8 Ω.png") == b"stored" and z.getinfo("assets/UTF-8 Ω.png").compress_type == 0,
                      "Changed stored asset")
                check(all(not p.endswith(("TEMPLATE.SF", "absent.txt")) for p in z.namelist()), "Template-only data leaked")
            if template == packed:
                for name, data in (project | expected).items():
                    check(compressed(output, name) == data, "Recompressed during project build: " + name)
    print(json.dumps({"timings": timings, "bytes": sizes,
                      "secondsMedian": {k: statistics.median(r["seconds"] for r in rows)
                                        for k, rows in timings.items()},
                      "runtimeBytes": archive.stat().st_size,
                      "originalBytes": sum((legacy / n).stat().st_size for n in LIBS)}), flush=True)
    index = packed / "runtime.json"
    saved = index.read_bytes()
    manifest = json.loads(saved)
    manifest["libraries"][LIBS[0]] = "a" * 64
    index.write_text(json.dumps(manifest))
    run(args.php, payload, "verify", stage, packed, output, aapt, reject="Changed runtime")
    del manifest["libraries"][LIBS[0]]
    index.write_text(json.dumps(manifest))
    run(args.php, payload, "append", stage, packed, reject="Incomplete Android runtime")
    index.write_bytes(saved)
    run(args.php, payload, "append", stage, packed, reject="Duplicate APK entry")
    shutil.copyfile(base, output)
    conflict = stage / LIBS[0]
    conflict.write_bytes(b"invalid")
    run(args.php, payload, "append", stage, packed, reject="reserved Android runtime library")
    conflict.unlink()
    with zipfile.ZipFile(archive, "a") as z:
        z.writestr("assets/extra", b"unexpected")
    run(args.php, payload, "append", stage, packed, reject="Changed Android runtime archive")
    run(tool, "--append-runtime", archive, output, reject="Unexpected runtime archive contents")
    print("PASS: both ABIs, exact compressed bytes, staged plugin, asset preservation and six negative cases")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("helper", type=Path)
    parser.add_argument("--php", default="php")
    parser.add_argument("--source-apk", type=Path)
    parser.add_argument("--repeat", type=int, default=1, choices=range(1, 11))
    with tempfile.TemporaryDirectory(prefix="surface-android-archive-") as temp:
        test(parser.parse_args(), Path(temp))
