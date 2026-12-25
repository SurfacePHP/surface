#!/usr/bin/env python3
"""Use the installed skeleton to build an independent, unlisted, local Composer plugin."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import platform
import shutil
import subprocess as sp
import zipfile

from android_build import settings, template_runtime, verify_badging, verify_dex, verify_runtime


def require(condition, why):
    if not condition:
        raise RuntimeError(why)


def digest(path):
    with path.open("rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()


def build(cli, work, source):
    sdk = cli.parent
    work.mkdir(parents=True)
    home = work / "home"
    home.mkdir()
    env = dict(HOME=str(home), PATH=os.environ["PATH"], LANG="C.UTF-8", TMPDIR=str(work),
               LD_LIBRARY_PATH=str(sdk / "lib"), COMPOSER_HOME=str(home / "composer"), COMPOSER_ROOT_VERSION="dev-main",
               COMPOSER_DISABLE_NETWORK="1", ANDROID_HOME=os.environ["ANDROID_HOME"],
               SURFACE_ANDROID_APP_ID="dev.surfacephp.external", SURFACE_ANDROID_LABEL="External plugin",
               **settings((sdk / "sdk-version").read_text().strip()))
    commands = []

    def run(*command, cwd=work, error=None):
        result = sp.run(command, cwd=cwd, env=env, text=True, stdout=sp.PIPE, stderr=sp.STDOUT, timeout=240)
        commands.append({"command": list(map(str, command)), "cwd": str(cwd), "exit": result.returncode,
                         "expectedError": error, "outputSha256": hashlib.sha256(result.stdout.encode()).hexdigest()})
        print(command[0], str(command[1])[:140], result.returncode, flush=True)
        if error:
            require(result.returncode != 0 and error in result.stdout,
                    "Missing diagnostic " + error + ": " + result.stdout[-1100:])
        else:
            require(result.returncode == 0, result.stdout[-1100:])
        return result.stdout

    new = [cli, "plugin", "new", "demo-echo", "--android", "--vendor", "acme"]
    run(*new)
    plugin = work / "plugins/demo-echo"
    java = plugin / "android/DemoEcho.java"
    src = plugin / "src/DemoEcho.php"
    original = {p.relative_to(plugin): digest(p) for p in plugin.rglob("*") if p.is_file()}
    run(*new, error="File exists")
    require(original == {p.relative_to(plugin): digest(p) for p in plugin.rglob("*") if p.is_file()},
            "Regeneration overwrote a package")
    run(cli, "plugin", "new", "escape", "--vendor", "../outside", "--android", error="Invalid package")
    run(cli, "plugin", "check", plugin, error="Invalid library")
    run(cli, "plugin", "check", plugin, "--vendor", "acme")
    run(cli, "plugin", "new", "code-view", "--vendor", "acme", "--feature", "editor")
    run(cli, "plugin", "check", "plugins/code-view", "--vendor", "acme")
    require("acme/demo-echo" in (plugin / "README.md").read_text() and "namespace Acme\\DemoEcho;" in src.read_text(),
            "Vendor missing in generated files")
    if source:
        generated = work / "python"
        tool = source / "tools/plugin-skeleton/plugin.py"
        run("python3", tool, "new", "demo-echo", "--android", "--vendor", "acme", "--directory", generated)
        run("python3", tool, "check", plugin, "--vendor", "acme")
        for name, sha in original.items():
            require(sha == digest(generated / "demo-echo" / name), "Generator mismatch: " + str(name))

    project = work / "Проект third party"
    run(cli, "new", project)
    run(cli, "plugin", "add", "acme/demo-echo", cwd=project, error="Unknown local package")
    manifest = project / "composer.json"
    data = json.loads(manifest.read_bytes())
    data["repositories"] = [{"type": "path", "url": "../plugins/demo-echo",
                             "options": {"symlink": False, "reference": "config",
                                         "versions": {"acme/demo-echo": "1.2.3"}}}, {"packagist.org": False}]
    data["require"]["acme/demo-echo"] = "1.2.3"
    data["extra"] = {"surfacephp": {"devClient": {"demo_echo": ["ping"]}}}
    manifest.write_text(json.dumps(data, indent=4) + "\n")
    run(sdk / "php.bin", sdk / "composer.phar", "update", "--no-plugins", "--no-scripts", "--no-audit", "--no-cache",
        cwd=project)
    for entry in (java, src):
        copy = project / "vendor/acme/demo-echo" / entry.relative_to(plugin)
        require(copy.read_bytes() == entry.read_bytes() and copy.resolve().is_relative_to(project), "Wrong mirror")
    installed = project / "vendor/composer/installed.json"
    base = json.loads(installed.read_bytes())
    require(len(base["packages"]) == 1 and base["packages"][0]["version"] == "1.2.3", "Wrong version")
    before = digest(installed)
    run(cli, "plugin", "add", "device", cwd=project, error="Existing Composer project")
    require(digest(installed) == before, "Changed an existing Composer project")
    verify = [cli, "check", project, "--platform", "android"]
    for change, reason in [("abi", "Unsupported native plugin ABI"), ("duplicate", "Duplicate SurfacePHP plugin id"),
                           ("sources", "Invalid Android sources path")]:
        edited = json.loads(installed.read_bytes())
        metadata = edited["packages"][0]["extra"]["surfacephp"]
        if change == "abi":
            metadata["abi"] = 99
        elif change == "duplicate":
            edited["packages"].append(edited["packages"][0])
        else:
            metadata["android"]["sources"] = "../unsafe"
        saved = installed.read_bytes()
        installed.write_text(json.dumps(edited) + "\n")
        try:
            run(*verify, error=reason)
        finally:
            installed.write_bytes(saved)
    run(*verify)
    demo = Path(__file__).with_name("runtime") / "third-party/app.php"
    shutil.copyfile(demo, project / "app.php")
    artifacts = {}
    runtime = template_runtime(sdk / "android")
    for name, flags in [("third", []), ("third-dev", ["--dev"])]:
        apk = work / (name + ".apk")
        run(cli, "build", project, apk, "--platform", "android", *flags)
        tools = Path(env["ANDROID_HOME"]) / "build-tools/36.0.0"
        version = verify_badging(run(tools / "aapt", "dump", "badging", apk), env)
        version["compressedRuntimeSha256"] = verify_runtime(apk, runtime)
        with zipfile.ZipFile(apk) as z:
            registry = json.loads(z.read("assets/surface-plugins.json"))
            require(registry == {"demo_echo": "dev.acme.plugins.demo_echo.DemoEcho"}, "Wrong Android registry")
            version["dexCount"] = verify_dex(z, registry.values(), scanner=False)
            require(not any("libsurface_plugin_" in n for n in z.namelist()), "Unexpected native assets")
            base = "assets/surface-app/app/"
            if flags:
                entry = z.read(base + "dev.php")
                require(b"demo_echo" in entry and b"'ping'" in entry and not any(
                    p.startswith(base + "project/") for p in z.namelist()), "Wrong Dev Client route or embedded app")
            else:
                require(z.read(base + "project/app.php") == demo.read_bytes(), "Missing PHP entry")
        artifacts[name] = {"id": env["SURFACE_ANDROID_APP_ID"], **version, "apkSha256": digest(apk), "status": "PASS"}
    (work / "results.json").write_text(json.dumps(artifacts, indent=2) + "\n")
    report = {"host": platform.platform(), "sdk": (sdk / "sdk-version").read_text().strip(),
              "commands": commands, "artifacts": artifacts, "apiSha256": digest(src), "androidSha256": digest(java),
              "fixtureSha256": digest(demo)}
    (work / "build.json").write_text(json.dumps(report, indent=2) + "\n")
    print("Skeleton, Composer mirror, rejection checks, standalone and Dev Client builds passed")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("cli", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--source", type=Path, help="Compare with the Python generator from this checkout")
    args = parser.parse_args()
    os.umask(0o077)
    build(args.cli.resolve(), args.output.absolute(), args.source.resolve() if args.source else None)
