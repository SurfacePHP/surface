"""Exercise release binaries or rebuild the historical pinned desktop probes."""
import argparse
import ctypes as c
import hashlib
import json
import os
from pathlib import Path
import platform
import subprocess
import sys
import tempfile
import time
import traceback

system = {"win32":"windows","darwin":"macos","linux":"linux"}[sys.platform]
root = Path(__file__).resolve().parents[1]
def run(*args):
    subprocess.run(args, check=True)

def probe(path, name):
    lib = c.CDLL(str(path))
    lib.surface_plugin_id.restype = c.c_char_p
    assert lib.surface_plugin_id().decode() == name
    assert lib.surface_plugin_abi_version() == 1
    lib.surface_plugin_call.restype = c.c_void_p
    lib.surface_plugin_free.argtypes = [c.c_void_p]
    def call(op, **args):
        for _ in range(400):
            ptr = lib.surface_plugin_call(op.encode(), json.dumps(args).encode())
            assert ptr
            try:
                result = json.loads(c.string_at(ptr))
            finally:
                lib.surface_plugin_free(ptr)
            assert result["ok"], result
            value = result["value"]
            if op == "poll":
                if value["done"]:
                    return value["value"]
                time.sleep(.01)
            elif isinstance(value,dict) and "request" in value:
                op,args = "poll",{"request":value["request"]}
            else:
                return value
        raise TimeoutError(name)
    if name == "force_update":
        assert call("check",minimum=18) == {"installed":17,"minimum":18,"required":True}
        assert call("check",minimum=17) == {"installed":17,"minimum":17,"required":False}
    elif name == "device":
        info = call("info")
        assert info["platform"] == system and info["architecture"] == {
            "amd64": "x86_64", "arm64": "aarch64",
        }.get(platform.machine().lower(), platform.machine().lower()), info
    elif name == "background_tasks":
        assert call("schedule",id=7,delaySeconds=0)
        assert call("schedule",id=8,delaySeconds=120)
        assert call("cancel",id=8)
        assert call("drain") == [7] and call("drain") == []
    elif name == "screenshots":
        assert call("isProtected") is False
    elif name == "shortcuts":
        assert call("ids") == []
    print(name, "ABI passed", flush=True)

def build(folder, slug, target):
    name = slug.replace("-","_")
    src = folder/"native"/system
    if system == "macos":
        run("xcrun","--sdk","iphonesimulator","clang","-fobjc-arc","-fblocks",
            "-target","arm64-apple-ios17.0-simulator","-fsyntax-only",
            "-I",root/"platform/apple/plugins",folder/"native/apple-mobile/Plugin.m")
    if (src/"Cargo.toml").exists():
        for action in ("test","build"):
            run("cargo",action,"--locked","--quiet","--manifest-path",src/"Cargo.toml")
        suffix = {"windows":".dll","linux":".so","macos":".dylib"}[system]
        prefix = "" if system=="windows" else "lib"
        path = target/"debug"/f"{prefix}surface_plugin_{name}{suffix}"
    else:
        path = target/f"libsurface_plugin_{name}.dylib"
        run("bash",src/"build.sh",path)
    run(sys.executable,__file__,path,name)
    if system == "macos" and name in {"camera","location","share","biometrics"}:
        run(target/"worker",path,name)

def sha(path):
    with path.open("rb") as file:
        return hashlib.file_digest(file, "sha256").hexdigest()


def installed(libraries, report):
    if not __debug__ or not libraries.is_dir() or libraries.is_symlink() or report.exists() or report.is_symlink():
        raise ValueError("Use an existing library directory, a fresh report and Python without -O")
    libraries = libraries.resolve()
    pins = json.loads((root / "scripts/component-versions.json").read_bytes())
    prefix, suffix = {"windows": ("", ".dll"), "linux": ("lib", ".so"), "macos": ("lib", ".dylib")}[system]
    cases = {}
    for slug in pins["plugins"]:
        path = root / "plugins" / slug / "composer.json"
        manifest = json.loads(path.read_bytes())
        plugin = manifest["extra"]["surfacephp"]
        if "plugin" not in plugin or system not in plugin.get("desktopPlatforms", [system]):
            continue
        name = plugin["plugin"]
        if name != slug.replace("-", "_") or manifest["name"] != "surfacephp/" + slug:
            raise ValueError("Invalid plugin name: " + slug)
        file = libraries / f"{prefix}surface_plugin_{name}{suffix}"
        if file.is_symlink() or not file.is_file():
            raise ValueError("Missing release library: " + slug)
        cases[slug] = dict(file=file.name, sha256=sha(file), manifest=sha(path), status="NOT_RUN")
    if len(cases) != 22 or {p.name for p in libraries.iterdir()} != {row["file"] for row in cases.values()}:
        raise ValueError("Expected exactly 22 declared public desktop libraries")
    report.parent.mkdir(exist_ok=True, parents=True)
    tests = root / "tests"
    result = dict(host=platform.platform(), machine=platform.machine(), system=system, sdk=pins["sdk"],
                  test=sha(Path(__file__)), abi=sha(tests / "package-abi.py"), command=sys.argv,
                  level="runtime/ABI", status="FAIL", cases=cases)
    try:
        with tempfile.TemporaryDirectory() as temp:
            # No rebuilds, network, real devices or application-specific defaults.
            scratch = Path(temp).resolve()
            (scratch / "force-update.json").write_text('{"build":"17"}\n')
            env = dict(os.environ, SURFACE_DATA_DIR=str(scratch), SURFACE_PLUGIN_DIR=str(scratch),
                       SURFACE_APP_ID="dev.surfacephp.probe", PYTHONDONTWRITEBYTECODE="1")
            objc = {}
            if system == "macos":
                # These libraries dispatch to AppKit. They need an active main run loop.
                details = report.with_suffix(".objc.json")
                cmd = [sys.executable, tests / "macos-probes.py", "--plugins", root / "plugins",
                       "--libraries", libraries, "--report", details]
                subprocess.run(cmd, env=env, check=True, timeout=600)
                objc = json.loads(details.read_bytes())["cases"]
                if len(objc) != 11 or not objc.keys() <= cases.keys():
                    raise RuntimeError("Missing Objective-C release probes")
                result["objc"] = sha(details)
            for slug, record in cases.items():
                name, file = slug.replace("-", "_"), libraries / record["file"]
                try:
                    if slug in objc:
                        if objc[slug]["status"] != "PASS" or objc[slug]["librarySha256"] != record["sha256"]:
                            raise RuntimeError("Different Objective-C library tested")
                        record["observations"] = objc[slug]["observations"]
                    else:
                        for script in ("package-abi.py", "desktop-probes.py"):
                            cmd = [sys.executable, tests / script, file, name]
                            subprocess.run(cmd, check=True, env=env, timeout=30)
                    if sha(file) != record["sha256"]:
                        raise ValueError("Library changed: " + slug)
                    record["status"] = "PASS"
                except (OSError, ValueError, RuntimeError, subprocess.SubprocessError) as error:
                    record.update(status="FAIL", reason=str(error))
                    print(slug, error, file=sys.stderr)
        failed = [slug for slug, row in cases.items() if row["status"] != "PASS"]
        if failed:
            raise RuntimeError("Failed: " + ", ".join(failed))
        result["status"] = "PASS"
    finally:
        with report.open("x") as out:
            json.dump(result, out, indent=2)
            out.write("\n")
    print(system, len(cases), "release libraries passed; report SHA-256:", sha(report))


def historical():
    failed=[]
    with tempfile.TemporaryDirectory() as temp:
        target=Path(temp)/"target"
        target.mkdir()
        if system == "macos":
            run("clang","-fobjc-arc","-fblocks","-framework","Foundation",root/"tests/desktop-worker.m","-o",target/"worker")
        os.environ.update(CARGO_TARGET_DIR=str(target),SURFACE_DATA_DIR=temp,SURFACE_APP_ID="dev.surfacephp.probe")
        for row in (root/"tests/desktop-plugins.lock").read_text().splitlines():
            slug,rev=row.split()
            if system=="linux" and slug=="permissions": continue
            folder=Path(temp)/slug
            print("::group::"+slug,flush=True)
            try:
                run("git","init","-q",folder)
                run("git","-C",folder,"fetch","-q","--depth=1",f"https://github.com/SurfacePHP/{slug}.git",rev)
                run("git","-C",folder,"checkout","-q","--detach",rev)
                build(folder,slug,target)
            except Exception:
                traceback.print_exc()
                failed.append(slug)
            print("::endgroup::",flush=True)
    if failed: sys.exit("Failed: "+", ".join(failed))


if __name__ == "__main__":
    if not __debug__:
        sys.exit("Run desktop probes without -O")
    if len(sys.argv) == 1:
        historical()
    elif len(sys.argv) == 3 and not sys.argv[1].startswith("-"):
        probe(Path(sys.argv[1]), sys.argv[2])
    else:
        parser = argparse.ArgumentParser(description=__doc__)
        parser.add_argument("--libraries", type=Path, required=True)
        parser.add_argument("--report", type=Path, required=True)
        args = parser.parse_args()
        installed(args.libraries, args.report)
