#!/usr/bin/env python3
"""Replay the trusted local release instructions on Linux, without user state or network access."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import shlex
import shutil
import subprocess as sp
import sys
import tempfile
import time


ROOT = Path(__file__).resolve().parents[1]


def require(ok, reason):
    if not ok:
        raise RuntimeError(reason)


def sha(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def blocks(file):
    return re.findall(r"^```sh\n(.*?)^```", file.read_text(), re.S | re.M)


def examples(guide, migration):
    start, update = blocks(migration)
    intro, demo, quick, cli, pairing, android, apple = blocks(guide)
    require(intro.rstrip().endswith("sh start-studio.sh") and demo.rstrip().endswith('"$demo/Application/surface"'),
            "Check interactive instructions separately with tests/studio-browser.php")
    require("adb -s emulator-" in pairing and '"$sdk" dev .' in pairing and "--platform android" in android,
            "Check the Android examples separately on a disposable emulator")
    require(apple.splitlines() == [
        'reports="$(mktemp -d)"',
        'python3 -B checks/macos-probes.py --report "$reports/macos.json"',
        'bash checks/ios-probes.sh --report "$reports/ios.json"',
    ], "Expected both portable Apple probes")
    require(cli.rstrip().endswith('"$work/Export/surface" --check'), "Missing standalone check")
    for block in (start, update, intro, demo, quick, cli, pairing, android, apple):
        sp.run(["sh", "-n"], input=block, text=True, check=True)
    return start, update, demo, quick, cli, apple


def instructions(work, kit, previous, extra, output, full):
    version = json.loads((kit / "versions.json").read_bytes())["sdk"]
    previous_version = (previous / "install-linux-x64.txt").read_text().split()[0]
    guide = kit / "START-HERE.md"
    migration = kit / "docs/migration-1.0.md"
    for origin, supplied in [(ROOT / "scripts/local-kit/START-HERE.md", guide),
                             (ROOT / "docs/migration-1.0.md", migration)]:
        require(sha(origin) == sha(supplied), "Guide differs from current source: " + str(supplied))
    cases = {}
    report = {"command": sys.argv, "runnerSha256": sha(Path(__file__)), "version": version,
              "previous": previous_version, "cases": cases,
              "sources": {str(p): sha(p) for p in [guide, migration, kit / "SHA256SUMS", previous / "install-linux-x64.txt"]}}
    home = work / "Home Ω"
    home.mkdir()
    env = dict(HOME=str(home), LANG="C.UTF-8", PATH="/usr/bin:/bin", TMPDIR=str(work),
               COMPOSER_DISABLE_NETWORK="1", COMPOSER_HOME=str(home / "composer"),
               XDG_CACHE_HOME=str(home / "cache"), XDG_DATA_HOME=str(home / "data"), XDG_CONFIG_HOME=str(home / "config"))

    def run(name, script, *expect, cwd=kit, timeout=210):
        log = output / (name + ".log")
        path = output / (name + ".sh")
        path.write_text("#!/bin/sh\nset -eu\n" + script + "\n")
        record = cases[name] = {"status": "FAIL", "sha256": sha(path), "expected": list(expect)}
        start = time.monotonic()
        try:
            with log.open("xb") as stream:
                result = sp.run(["sh", path], cwd=cwd, env=env, stdin=sp.DEVNULL, timeout=timeout,
                                stdout=stream, stderr=sp.STDOUT)
            record.update(exit=result.returncode)
            require(result.returncode == 0, f"{name} failed: see {log}")
            text = log.read_text()
            for phrase in expect:
                require(phrase in text, f"Missing {phrase!r}: see {log}")
            record.update(status="PASS")
            return text
        finally:
            record.update(seconds=round(time.monotonic() - start, 3), logSha256=sha(log))
            print(name, record["status"], record["seconds"], flush=True)
            tmp = output / "results.tmp"
            tmp.write_text(json.dumps(report, ensure_ascii=False, indent=2) + "\n")
            tmp.replace(output / "results.json")

    start, update, demo, quick, cli, apple = examples(guide, migration)
    portable = apple.replace('reports="$(mktemp -d)"', 'reports=' + shlex.quote(str(output)))
    run("apple-sources", portable.replace(" --report ", " --check-sources --report "),
        "11 local plugin source sets verified", "10 local plugin sources verified")
    for target, count in (("ios", 10), ("macos", 11)):
        path = output / (target + ".json")
        data = json.loads(path.read_bytes())
        require(data["level"] == "analysis" and data["status"] == "PASS" and not data["commands"]
                and data["source"]["sha256"] == sha(kit / "catalog/catalog.json")
                and len(data["source"]["packages"]) == count, "Unexpected Apple source check: " + target)
        report["sources"][target + "Inputs"] = sha(path)
    run("demo", demo.rstrip() + " --check", "Updated linux", "Count: 2")
    version_line = "SurfacePHP " + version
    text = run("cli", cli, version_line, "Updated linux", "Count: 2")
    require(text.count("Updated linux") >= 2, "Missing SDK or standalone Device output")
    run("restore", start + r'''
"$sdk" new "$SURFACE_V1_HOME/App"
cd "$SURFACE_V1_HOME/App"
"$sdk" plugin add device clipboard
cp "$kit/examples/device/app.php" app.php
copy="$SURFACE_V1_HOME/Copy Ω"
mkdir "$copy"
cp composer.json composer.lock app.php "$copy"
cd "$copy"
"$sdk" plugin sync
cmp composer.json ../App/composer.json
cmp composer.lock ../App/composer.lock
cmp vendor/surfacephp/device/src/Device.php ../App/vendor/surfacephp/device/src/Device.php
test -f vendor/surfacephp/clipboard/composer.json
test -d .surface/local/packages
"$sdk" check .
"$sdk" build . "$SURFACE_V1_HOME/Export"
"$SURFACE_V1_HOME/Export/surface" --check
''', version_line, "Updated linux", "Count: 2")
    first = "SurfacePHP " + previous_version
    text = run("rollback", update.replace("/path/to/old-release", shlex.quote(str(previous))),
               version_line, first, "Count: 2")
    require(re.findall(r"^SurfacePHP \S+$", text, re.M)[-2:] == [version_line, first]
            and text.count("Count: 2") == 3, "Incorrect upgrade, rollback or existing app check")
    if extra:
        doc = extra / "START-HERE.md"
        report["sources"][str(doc)] = sha(doc)
        env["SURFACE_V1_PUBLIC"] = str(kit)
        if (extra / "with-catalog.sh").exists():
            report["sources"]["supplementLauncher"] = sha(extra / "with-catalog.sh")
            require((extra / "install-linux-x64.txt").read_bytes() == (kit / "install-linux-x64.txt").read_bytes(),
                    "The supplemental kit is pinned to a different SDK")
            run("supplement-mismatch", 'if SURFACE_V1_PUBLIC="$HOME" sh with-catalog.sh studio --install-only; '
                'then exit 1; fi\necho "Rejected mismatched kit"', "Rejected mismatched kit", cwd=extra)
            if full:
                run("supplement-verify", 'sh with-catalog.sh verify --package sqlite', "install PASS",
                    "composer/sqlite PASS", "linux/sqlite PASS", cwd=extra, timeout=600)
        (steps,) = blocks(doc)
        run("supplement", steps, *[op + " verified" for op in ("Write", "Retry", "Read", "Cleanup")], cwd=extra)
    if full:
        for n, command in enumerate(quick.splitlines(), 1):
            run(f"verify-{n}", command, "install PASS", "Results:", timeout=600)
    print("Documentation, clean sync and real update/rollback passed", flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for arg in ("kit", "previous", "report"):
        parser.add_argument(arg, type=Path)
    parser.add_argument("--extra", type=Path, help="Trusted supplemental kit with a matching command example")
    parser.add_argument("--full", action="store_true", help="Run all verification examples, including each package")
    args = parser.parse_args()
    if [r["ifname"] for r in json.loads(sp.check_output(["ip", "-j", "link"]))] != ["lo"]:
        parser.error("Run through tests/loopback-only.sh")
    os.umask(0o077)
    args.report.mkdir(parents=True)
    with tempfile.TemporaryDirectory(prefix="surface-instructions-") as tmp:
        work = Path(tmp)
        kit = work / "local"
        # No references to a source tree, previous SDK or caches in this kit.
        shutil.copytree(args.kit, kit, ignore=shutil.ignore_patterns("sources", "linux"))
        extra = work / "Additional" if args.extra else None
        if extra:
            shutil.copytree(args.extra, extra)
        instructions(work, kit, args.previous.resolve(), extra, args.report.resolve(), args.full)


if __name__ == "__main__":
    main()
