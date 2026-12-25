#!/usr/bin/env python3
"""Build and inspect WebView examples using only an installed SDK and prepared fixtures."""
import argparse
import hashlib
import io
import json
import os
from pathlib import Path
import platform
import subprocess as sp
import sys
import tempfile
import zipfile

from android_build import dex_definitions, settings, verify_badging

TESTS = Path(__file__).resolve().parent
NAMES = ("webplain", "laravel", "symfony")


def digest(file):
    with file.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def check(ok, reason):
    if not ok:
        raise ValueError(reason)


def build(name, sdk, out, env):
    apk = out / (name + ".apk")
    app = "dev.surfacephp." + name
    script = TESTS / "web-frameworks/android.sh"
    sp.run(["bash", script, name, apk], check=True, env=env, timeout=300, cwd=out)
    tools = Path(env["ANDROID_HOME"]) / "build-tools/36.0.0"
    sp.run([tools / "apksigner", "verify", apk], check=True, env=env)
    manifest = sp.check_output([tools / "aapt", "dump", "badging", apk], text=True, env=env)
    version = verify_badging(manifest, dict(env, SURFACE_ANDROID_APP_ID=app))
    check("compileSdkVersion='36'" in manifest.splitlines()[0], "Wrong Android SDK")
    check("name='dev.surfacephp.web.WebActivity'" in manifest, "Missing WebActivity")
    perms = sp.check_output([tools / "aapt", "dump", "permissions", apk], text=True, env=env)
    check(perms.count("uses-permission:") == 1 and "android.permission.INTERNET" in perms,
          "Unexpected permission in a WebView project")
    libs = {}
    with zipfile.ZipFile(apk) as z:
        check(z.testzip() is None and len(set(z.namelist())) == len(z.namelist()), "Corrupt APK")
        arches = ("arm64-v8a", "x86_64")
        check({p for p in z.namelist() if p.startswith("lib/") and not p.endswith("/")} ==
              {f"lib/{abi}/libsurface_php_cli.so" for abi in arches}, "Unexpected WebView native library set")
        for arch in arches:
            lib = "lib/" + arch + "/libsurface_php_cli.so"
            with z.open(lib) as stream:
                libs[arch] = hashlib.file_digest(stream, "sha256").hexdigest()
            check(libs[arch] == digest(sdk.parent / "android/web" / lib), "Wrong PHP CLI: " + arch)
        dex = z.read("classes.dex")
        check([p for p in z.namelist() if p.endswith(".dex")] == ["classes.dex"]
              and dex == (sdk.parent / "android/web/dex/classes.dex").read_bytes()
              and list(dex_definitions(dex)).count(b"Ldev/surfacephp/web/WebActivity;") == 1,
              "Expected a single WebView host matching the SDK")
        check(z.read("assets/web-router.php") == (sdk.parent / "sdk/web-router.php").read_bytes(),
              "Wrong router")
        check((b"'unsafe-eval'" in z.read("assets/router.php")) == (name == "laravel"), "Wrong CSP")
        content = z.read("assets/project.zip")
        config = json.loads(z.read("assets/config.json"))
        check(config == {"public": "public", "entry": "index.php", "version": hashlib.sha256(content).hexdigest()},
              "Incorrect project configuration")
    with zipfile.ZipFile(io.BytesIO(content)) as project:
        check(project.testzip() is None, "Corrupt project")
        files = set(project.namelist())
        required = {"public/index.php"}
        required.update({"public/assets/app.js", "public/assets/app.css"} if name == "webplain"
                        else {"vendor/autoload.php", "public/upload.js", "report.php"})
        if name == "symfony":
            required.update({"public/stimulus.js", "public/live.js"})
        check(required <= files, f"Missing: {required - files}")
        check(not any(p.startswith((".surface/", ".git/", ".env", "node_modules/")) or
                      p.endswith((".keystore", ".jks")) for p in files), "Unexpected development file")
    return {"status": "PASS", "apkSha256": digest(apk), "id": app, **version, "libraries": libs,
            "project": config["version"], "files": len(files), "script": digest(script)}


def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("sdk", type=Path)
    ap.add_argument("output", type=Path)
    ap.add_argument("--app", action="append", choices=NAMES)
    ap.add_argument("--fixtures", type=Path, default=os.getenv("SURFACE_WEB_FIXTURES"))
    args = ap.parse_args()
    apps = args.app or NAMES
    sdk, out = args.sdk.resolve(strict=True), args.output.absolute()
    if any(name != "webplain" for name in apps) and not args.fixtures:
        ap.error("Provide --fixtures from tests/web-frameworks/prepare.sh")
    os.umask(0o077)
    out.mkdir(parents=True)
    cases = {}
    version = (sdk.parent / "sdk-version").read_text().strip()
    result = {"host": platform.platform(), "sdkSha256": digest(sdk), "sdk": version, "command": sys.argv,
              "runnerSha256": digest(Path(__file__)), "cases": cases}
    with tempfile.TemporaryDirectory(prefix="Surface Web Ω ") as tmp:
        env = {k: v for k, v in os.environ.items() if k in ("PATH", "ANDROID_HOME", "ANDROID_SDK_ROOT", "JAVA_HOME")}
        env.update(HOME=tmp, XDG_CACHE_HOME=tmp + "/cache", TMPDIR=tmp, LANG="C.UTF-8", SURFACE_SDK=str(sdk),
                   COMPOSER_HOME=tmp + "/composer", COMPOSER_DISABLE_NETWORK="1", **settings(version))
        if args.fixtures:
            env["SURFACE_WEB_FIXTURES"] = str(args.fixtures.resolve(strict=True))
        for name in apps:
            try:
                cases[name] = build(name, sdk, out, env)
            except (ValueError, OSError, KeyError, zipfile.BadZipFile, sp.SubprocessError) as exc:
                cases[name] = {"status": "FAIL", "reason": str(exc)}
            print(name, cases[name], flush=True)
            (out / "results.json").write_text(json.dumps(result, indent=2) + "\n")
    return int(any(row["status"] != "PASS" for row in cases.values()))


if __name__ == "__main__":
    sys.exit(main())
