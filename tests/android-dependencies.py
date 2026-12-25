#!/usr/bin/env python3
"""Resolve each Android dependency graph without loading or uploading any application code."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess as sp
import sys
import tempfile
import zipfile


TASK = """
tasks.register('surfaceDependencies') {
    doLast {
        def rows = [:]
        [configurations.releaseRuntimeClasspath, configurations.releaseCompileClasspath].each { graph ->
            graph.resolvedConfiguration.resolvedArtifacts.each { a ->
                def id = a.moduleVersion.id.toString() + '/' + a.file.name
                def digest = java.security.MessageDigest.getInstance('SHA-256')
                a.file.withInputStream { input ->
                    byte[] buffer = new byte[65536]
                    int n
                    while ((n = input.read(buffer)) != -1) digest.update(buffer, 0, n)
                }
                rows[id] = digest.digest().encodeHex().toString()
            }
        }
        file('resolved.json').text = groovy.json.JsonOutput.toJson(rows.sort())
    }
}
"""


def graphs(catalogs):
    groups = {}
    for base in catalogs:
        index = json.loads((base / "catalog.json").read_bytes())
        for package, entry in index["packages"].items():
            name = package.split("/")[1]
            if not re.fullmatch(r"[a-z0-9-]+", name):
                raise ValueError("Invalid package slug")
            file = base / "packages" / f"{name}-{entry['version']}.zip"
            if hashlib.sha256(file.read_bytes()).hexdigest() != entry["sha256"]:
                raise ValueError("Wrong package checksum: " + name)
            with zipfile.ZipFile(file) as archive:
                data = json.loads(archive.read("composer.json"))
            dependencies = data.get("extra", {}).get("surfacephp", {}).get("android", {}).get("maven", [])
            if dependencies:
                for coordinate in dependencies:
                    if not re.fullmatch(r"[\w.-]+:[\w.-]+:\d[\w.-]*", coordinate) or ".." in coordinate:
                        raise ValueError("Expected a pinned coordinate")
                groups.setdefault(tuple(sorted(dependencies)), []).append(name)
    if groups:
        groups.setdefault(tuple(sorted({value for graph in groups for value in graph})), []).append("combined")
    return groups


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("sdk", type=Path)
    parser.add_argument("report", type=Path)
    parser.add_argument("catalog", type=Path, nargs="+")
    parser.add_argument("--download", action="store_true", help="Allow Gradle to use Google Maven and Maven Central")
    parser.add_argument("--verify", type=Path, help="Require the same artifact set and hashes as this report")
    args = parser.parse_args()
    if not os.getenv("GRADLE_USER_HOME"):
        parser.error("Set GRADLE_USER_HOME to an isolated cache")
    if args.report.exists():
        parser.error("Choose a fresh report file")
    os.umask(0o077)
    gradle = os.getenv("GRADLE", "gradle")
    env = {k: os.environ[k] for k in ("ANDROID_HOME", "JAVA_HOME", "PATH", "GRADLE_USER_HOME", "TMPDIR")
           if k in os.environ}
    resolved = {}
    reference = json.loads(args.verify.read_bytes())["graphs"] if args.verify else None
    script = (args.sdk / "android/libraries.gradle").read_text()
    report = {"host": sys.platform, "command": sys.argv, "runner": hashlib.sha256(Path(__file__).read_bytes()).hexdigest(),
              "build": hashlib.sha256(script.encode()).hexdigest(), "graphs": resolved}
    with tempfile.TemporaryDirectory(prefix="surface-deps-") as folder:
        work = Path(folder)
        env.update(HOME=folder, LANG="C.UTF-8")
        (work / "build.gradle").write_text(script + TASK)
        (work / "settings.gradle").write_text("rootProject.name = 'surface'\n")
        (work / "gradle.properties").write_text("android.useAndroidX=true\n")
        (work / "AndroidManifest.xml").write_text("<manifest><application/></manifest>")
        flags = [] if args.download else ["--offline"]
        cmd = [gradle, "--max-workers=2", "-Dorg.gradle.jvmargs=-Xmx1100m", "-Dorg.gradle.daemon.idletimeout=60000",
               *flags, "-PsurfaceId=org.example.test", "surfaceDependencies"]
        version = sp.check_output([gradle, "--version"], text=True, env=env, cwd=folder)
        if "Gradle 8.14.5" not in version:
            raise ValueError("Use Gradle 8.14.5")
        report["gradle"] = version.strip()
        for coords, names in graphs(args.catalog).items():
            label = ",".join(sorted(names))
            item = resolved[label] = {"coordinates": coords, "status": "FAIL"}
            (work / "maven.json").write_text(json.dumps(coords))
            (work / "resolved.json").unlink(missing_ok=True)
            print("Resolving", label, flush=True)
            result = sp.run(cmd, cwd=work, env=env, timeout=480)
            if not result.returncode:
                item["artifacts"] = json.loads((work / "resolved.json").read_bytes())
                if not item["artifacts"]:
                    raise ValueError("No resolved dependencies for " + label)
                if reference is None or item["artifacts"] == reference.get(label, {}).get("artifacts"):
                    item["status"] = "PASS"
                else:
                    item["reason"] = "Artifact hash or selection changed"
            print(label, item["status"], len(item.get("artifacts", {})), flush=True)
            args.report.write_text(json.dumps(report, indent=2) + "\n")
    if reference is not None and reference.keys() != resolved.keys():
        raise ValueError("Dependency graph selection changed")
    return int(not resolved or any(item["status"] != "PASS" for item in resolved.values()))


if __name__ == "__main__":
    sys.exit(main())
