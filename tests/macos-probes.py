"""Build local macOS plugin sources and exercise their real dylib ABI on a Mac."""
import argparse
import json
import os
from pathlib import Path
import platform
import re
import signal
import subprocess as sp
import sys
import tempfile
import uuid

from apple_probe_sources import digest, packages

HERE = Path(__file__).resolve().parent
PACKAGES = ("biometrics", "camera", "clipboard", "files", "haptics", "location", "network",
            "notifications", "permissions", "secure-storage", "share")
PROBE = HERE / "macos-probes.m"


def inputs(path, slug):
    directory = (path / slug / "native").resolve()
    files = {}
    queue = [directory / "macos" / name for name in ("plugin.m", "build.sh")]
    while queue:
        current = queue.pop().resolve()
        if not current.is_relative_to(directory) or not current.is_file():
            raise FileNotFoundError("Missing local input: " + str(current))
        if current in files:
            continue
        files[current] = digest(current)
        text = current.read_text()
        if current.name == "plugin.m" and f'#define PLUGIN_ID "{slug.replace("-", "_")}"' not in text:
            raise RuntimeError("Wrong plugin identifier: " + slug)
        queue.extend(current.parent / name for name in re.findall(r'^#(?:include|import) "([^"]+)"', text, re.M))
    return {str(p): h for p, h in sorted(files.items())}


def execute(args, folder, report):
    if sys.platform != "darwin":
        raise FileNotFoundError("Native macOS probes require a Mac and Xcode command line tools")
    arch = platform.machine()
    env = {k: v for k, v in os.environ.items() if k in ("PATH", "HOME", "LANG", "DEVELOPER_DIR")}
    env.update(SURFACE_MACOS_ARCH=arch, TMPDIR=str(folder), CLANG_MODULE_CACHE_PATH=str(folder / "modules"))
    binary = folder / "probe"
    service = "dev.surfacephp.probe." + uuid.uuid4().hex

    def run(record, *command, identity=service):
        command = list(map(str, command))
        record["commands"].append(command)
        result = sp.run(command, env=dict(env, SURFACE_APP_ID=identity), cwd=folder, stdin=sp.DEVNULL,
                        stdout=sp.PIPE, timeout=120, check=True, text=True)
        return result.stdout.strip()

    report["compiler"] = run(report, "xcrun", "--sdk", "macosx", "clang", "--version").splitlines()[0]
    run(report, "xcrun", "--sdk", "macosx", "clang", "-fobjc-arc", "-fblocks",
        "-framework", "Foundation", "-framework", "CoreFoundation", PROBE, "-o", binary)
    run(report, "codesign", "--force", "--sign", "-", binary)
    report["probeSha256"] = digest(binary)
    for slug, record in report["cases"].items():
        name = slug.replace("-", "_")
        library = (args.libraries or folder) / f"libsurface_plugin_{name}.dylib"

        def probe(stage, identity=service):
            line = run(record, binary, library, name, stage, identity=identity)
            if not re.fullmatch(r"PASS [1-9]\d* operations, [1-9]\d* handles, [1-9]\d* replies freed", line):
                raise RuntimeError("Unexpected probe result for " + slug)
            record["observations"][stage] = line
            print(slug, stage, line, flush=True)

        try:
            if args.libraries is None:
                run(record, "bash", args.plugins / slug / "native/macos/build.sh", library)
                run(record, "codesign", "--force", "--sign", "-", library)
            if library.is_symlink() or not library.is_file():
                raise RuntimeError("Expected a regular plugin library")
            run(record, "codesign", "--verify", "--strict", library)
            record["librarySha256"] = digest(library)
            probe("abi")
            if args.keychain and slug == "secure-storage":
                record["testService"] = service + ".surface.secure-storage"
                try:
                    probe("create")
                    probe("isolated", service + ".other")
                    probe("read")
                finally:
                    probe("cleanup")
            if record["sources"] != inputs(args.plugins, slug):
                raise RuntimeError("Package changed during run")
            if record["librarySha256"] != digest(library):
                raise RuntimeError("Library changed during run")
            record["status"] = "PASS"
        except (OSError, RuntimeError, sp.SubprocessError) as exc:
            record.update(status="FAIL", reason=str(exc))
            print(slug, "FAIL", exc, file=sys.stderr)
    if any(row["status"] != "PASS" for row in report["cases"].values()):
        raise RuntimeError("One or more macOS probes failed")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--plugins", type=Path, help="Trusted local plugin root (default: kit or checkout)")
    parser.add_argument("--libraries", type=Path, help="Verify and exercise already signed release dylibs")
    parser.add_argument("--package", action="append", choices=PACKAGES)
    parser.add_argument("--report", type=Path, required=True)
    parser.add_argument("--check-sources", action="store_true", help="Check local inputs only, without Xcode")
    parser.add_argument("--keychain", action="store_true", help="Exercise temporary data in an isolated test account")
    args = parser.parse_args()
    if args.report.exists() or args.report.is_symlink():
        parser.error("Choose a new report file")
    if args.libraries:
        if args.check_sources or not args.libraries.is_dir() or args.libraries.is_symlink():
            parser.error("--libraries requires a directory and a runtime run")
        args.libraries = args.libraries.resolve()
    if args.keychain and (args.check_sources or (args.package and "secure-storage" not in args.package)):
        parser.error("--keychain requires a runtime run including secure-storage")
    cases = {slug: dict(status="NOT_RUN", commands=[], observations={}) for slug in args.package or PACKAGES}
    report = dict(host=platform.platform(), argv=sys.argv, commands=[], cases=cases,
                  level="analysis" if args.check_sources else "runtime/ABI", status="NOT_RUN")
    try:
        report["inputs"] = {p.name: digest(p) for p in (Path(__file__), PROBE, HERE / "apple_probe_sources.py")}
        with packages(args.plugins, cases, report) as directory:
            args.plugins = directory
            for slug, case in cases.items():
                case["sources"] = inputs(args.plugins, slug)
                if args.check_sources:
                    case["status"] = "PASS"
            if args.check_sources:
                print(len(cases), "local plugin source sets verified; libraries not built or run")
            else:
                with tempfile.TemporaryDirectory(prefix="Surface probes ") as tmp:
                    execute(args, Path(tmp).resolve(), report)
        report["status"] = "PASS"
    except (Exception, KeyboardInterrupt) as exc:
        state = "BLOCKED" if isinstance(exc, FileNotFoundError) else "FAIL"
        report.update(status=state, reason=str(exc))
        print(state, exc, file=sys.stderr)
    finally:
        args.report.parent.mkdir(exist_ok=True, parents=True)
        with args.report.open("x") as out:
            json.dump(report, out, indent=2)
            out.write("\n")
    return int(report["status"] != "PASS")


if __name__ == "__main__":
    os.umask(0o077)
    signal.signal(signal.SIGTERM, signal.default_int_handler)
    sys.exit(main())
