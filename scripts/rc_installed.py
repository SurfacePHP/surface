"""Check an installed candidate against the Linux SDK, offline catalog and actual APKs."""
import argparse
import hashlib
import io
import json
from pathlib import Path, PurePosixPath
import re
import stat
import zipfile

from rc_evidence import (
    ROOT, TESTS, HEX, check_installation, checked_commands, cli, digest, jvm, load, package_inventory,
    pairing, require, sha,
)
from rc_artifacts import check_path
from android_build import RUNTIME_LIBRARIES, compressed_member, verify_dex, verify_runtime, version_code


def member(z, name):
    with z.open(name) as f:
        return hashlib.file_digest(f, "sha256").hexdigest()


def inventory(kit, report):
    """Bind the public-only runner, installed CLI, catalog and selected versions."""
    sdk = kit / "surface-sdk-linux-x64.zip"
    catalog = kit / "catalog"
    index = load(catalog / "catalog.json")
    packages = {key.removeprefix("surfacephp/"): value for key, value in index["packages"].items()}
    pins = load(ROOT / "scripts/component-versions.json")
    require(report["schema"] == index["schema"] == 1 and report["host"].startswith("Linux-")
            and report["version"] == pins["sdk"] == index["sdk"] and report["php"].startswith("PHP 8.5.12 ")
            and report["sdkSha256"] == digest(sdk) and report["fixturesSha256"] is None
            and report["catalogs"] == [{"sha256": digest(catalog / "catalog.json"), "entries": 35}]
            and len(packages) == 35 and {k: p["version"] for k, p in packages.items()} ==
            {**pins["plugins"], "dev-client": pins["dev-client"]}
            and report["selection"] == {name: packages[name] for name in pins["plugins"]},
            "Unexpected public SDK, catalog, selection or host")
    for key, name in {"runner": "acceptance.py", "processRunner": "acceptance_process.py",
                      "androidBuild": "android_build.py", "packageAbi": "package-abi.py",
                      "packageFixture": "runtime/package/app.php"}.items():
        require(report[key + "Sha256"] == digest(TESTS / name), "Different acceptance input: " + name)
    installation = report["tests"]["install"]
    checked_commands(installation)
    commands = [c["argv"] for c in installation["commands"]]
    launcher = commands[1][0]
    root = PurePosixPath(launcher).parent
    release = commands[0][-1]
    require(installation["plugins"] == installation["selected"] == 34 and installation["level"] == "runtime"
            and root.is_absolute() and root.name == "Установка SDK" and PurePosixPath(launcher).name == "surface"
            and commands == [["sh", release + "/install.sh", "--from", release], [launcher, "--version"],
                             [launcher, "--help"], [str(root / "php.bin"), "-n", "-v"], [launcher, "plugin", "list"]],
            "Different installed CLI or missing checks")
    with zipfile.ZipFile(sdk) as z:
        require(z.read("sdk-version").decode().strip() == pins["sdk"]
                and z.read("catalog.sha256").decode().strip() == report["catalogs"][0]["sha256"]
                and member(z, "surface") == installation["cliSha256"], "Different installed archive")
        assets = json.loads(z.read("plugin-assets.json"))
    require(digest(kit / "install.sh") == digest(ROOT / "installer/install.sh"), "Wrong installer")
    return sdk, packages, assets


def verify_results(report, names):
    require(set(report["tests"]) == set(names) and report["counts"] == {"PASS": len(names)},
            "Missing, failed or extra cases")
    for name, row in report["tests"].items():
        checked_commands(row)
        if name == "install" or name.startswith("profile/"):
            require(not any("expectedError" in cmd for cmd in row["commands"]),
                    "Unexpected negative command in " + name)


def project_commands(tests, group, selected, libs):
    """Compare the invocation sequence, including the two negative AdMob checks."""
    cli = tests["install"]["commands"][1]["argv"][0]
    sdk = PurePosixPath(cli).parent
    first = tests["composer/" + group]["commands"][0]
    root = PurePosixPath(first["argv"][-1])
    require(root.parent.parent == sdk.parent and root.name == "Проект Ω" and root.parent.name.startswith("case-"),
            "Unexpected project location")
    project = str(root)
    bundle = root.parent / "Standalone bundle"
    php = [str(sdk / "php.bin"), "-n"]
    plugins = [*php, str(sdk / "plugins.php")]
    features = [*plugins, "features", project]
    expected = {
        "composer": [[cli, "new", project], *([[cli, "plugin", "add", *selected]] if selected else []), features],
        "linux": [[cli, "check", project], [cli, "build", project, str(bundle)],
                  [str(bundle / "surface"), "--check"]],
    }
    if selected:
        expected["remove"] = [[cli, "plugin", "remove", *selected], features, [*plugins, "discover", project]]
    for target in ("android", "ios"):
        check = [cli, "check", project, "--platform", target]
        config = ([*plugins, "discover", project] if target == "android"
                  else [*php, str(sdk / "mobile.php"), "ios-link", project])
        expected[target] = [*([check] if "admob" in selected else []), check, config]
    for target, wanted in expected.items():
        calls = tests[target + "/" + group]["commands"]
        negative = target in ("android", "ios") and "admob" in selected
        require([c.get("expectedError") for c in calls] ==
                (["Missing or invalid SURFACE_ADMOB_APP_ID"] if negative else []) + [None] * (len(calls) - int(negative)),
                "Unexpected failure in " + target + "/" + group)
        if target == "linux":
            probes = calls[len(wanted):]
            require(len(probes) == len(libs), "Wrong number of ABI probes")
            seen = set()
            for call in probes:
                python, script, lib, plugin = call["argv"]
                name = "libsurface_plugin_" + plugin + ".so"
                require(re.fullmatch(r"python(?:3(?:\.\d+)?)?", PurePosixPath(python).name)
                        and script.endswith("/tests/package-abi.py") and call["cwd"] == str(sdk.parent)
                        and lib == str(bundle / "lib/plugins" / name)
                        and "linux/" + name in libs and name not in seen, "Unexpected ABI probe")
                seen.add(name)
            calls = calls[:len(wanted)]
        require([c["argv"] for c in calls] == wanted and
                all(c["cwd"] == (project if c["argv"][:2] == [cli, "plugin"] else str(sdk.parent)) for c in calls),
                "Different SDK or project in " + target + "/" + group)


def public_projects(kit, report):
    """Every project includes a real Linux export. Mobile checks here are configuration only."""
    _, packages, assets = inventory(kit, report)
    public = sorted(report["selection"])
    groups = {"empty": [], **{name: [name] for name in public}, "combined": public}
    require(report["projects"] == groups and report["targets"] == ["linux", "android", "ios"]
            and report["assetHashes"] == report["androidRuntime"] == {}, "Different project matrix")
    tests = report["tests"]
    expected = ["install"]
    ios_files = {}
    for group, selected in groups.items():
        for target in ("composer", "linux", "android", "ios", "remove"):
            if not selected and target == "remove":
                continue
            key = target + "/" + group
            level = "analysis" if target in ("android", "ios") else "runtime"
            require(tests[key]["level"] == level, "Wrong observation level: " + key)
            expected.append(key)
        meta, count = package_inventory(kit / "catalog", packages, selected)
        check_installation(tests["composer/" + group], meta, count)
        libs, registry, native, sources = {}, {}, [], {}
        for slug, spec in meta.items():
            if "plugin" not in spec:
                continue
            plugin = spec["plugin"]
            if "linux" in spec.get("desktopPlatforms", ["linux"]):
                key = f"linux/libsurface_plugin_{plugin}.so"
                libs[key] = assets[key]
            if "android" in spec:
                registry[plugin] = spec["android"]["class"]
            else:
                native.append(plugin)
            rel = "native/apple-mobile/Plugin.m"
            if slug not in ios_files:
                path = kit / "catalog/packages" / f"{slug}-{packages[slug]['version']}.zip"
                with zipfile.ZipFile(path) as z:
                    ios_files[slug] = member(z, rel)
                require(ios_files[slug] == digest(ROOT / "plugins" / slug / rel), "Stale iOS source: " + slug)
            sources[slug] = ios_files[slug]
        android = tests["android/" + group]
        require(tests["linux/" + group]["libraries"] == libs and android["registry"] == registry
                and android["native"] == sorted(native) and android["id"] == "dev.surfacephp.test.p" + group.replace("-", "")
                and tests["ios/" + group]["sources"] == sources, "Different platform inputs: " + group)
        project_commands(tests, group, selected, libs)
    verify_results(report, expected)
    return dict(projects=len(groups), cases=len(expected), standalone=len(groups), iosSources=len(ios_files))


def idle(result, sdk):
    with zipfile.ZipFile(sdk) as z:
        before = z.read("sdk/src/App.php")
        instrumented, count = re.subn(rb"public static function tick\(\): \?string\s*\{",
                                     lambda m: m.group() + b"\n        file_put_contents(getenv('TICK_TRACE'), "
                                     b"hrtime(true) . PHP_EOL, FILE_APPEND);", before)
        require(count == 1 and sha(before) == result["appClass"] == digest(ROOT / "src/App.php")
                and sha(instrumented) == result["instrumented"] and result["runtime"] == member(z, "surface-core.bin"),
                "Different idle probe, application class or runtime")
    require(result["idleWindows"] == 5 and result["chains"] == 2 and type(result["ticks"]) is int
            and result["ticks"] >= 12 and result["renderer"] == dict(renderer="cairo", disabled="gl,vulkan",
                                                                   software=False, sapi="embed"),
            "Missing idle, wakeup or renderer checks")
    return result


def studio(app, sdk, assets, packages):
    with zipfile.ZipFile(app) as z, zipfile.ZipFile(sdk) as source:
        names = [check_path(item.orig_filename) for item in z.infolist()]
        require(len(names) == len(set(names)) and
                all(stat.S_IFMT(i.external_attr >> 16) in (0, stat.S_IFDIR if i.is_dir() else stat.S_IFREG)
                    for i in z.infolist()) and all(name.split("/")[0] == "Application"
                and not any(p in (".env.local", ".surface", ".git") for p in PurePosixPath(name).parts)
                for name in names), "Unexpected Studio output")
        packages_used = json.loads(z.read("Application/app/vendor/composer/installed.json"))["packages"]
        require([(p["name"], p["version"]) for p in packages_used] ==
                [("surfacephp/device", packages["device"]["version"])], "Different Studio installation")
        require([p for p in names if p.startswith("Application/lib/plugins/")] ==
                ["Application/lib/plugins/libsurface_plugin_device.so"]
                and member(z, "Application/lib/plugins/libsurface_plugin_device.so") ==
                assets["linux/libsurface_plugin_device.so"] and (z.getinfo("Application/surface").external_attr >> 16) & 0o111
                and member(z, "Application/surface") == member(source, "app-launcher.sh")
                and member(z, "Application/surface.bin") == member(source, "surface-core.bin")
                and all(member(z, "Application/" + path) == member(source, path)
                        for path in ("lib/libphp.so", "sdk/src/App.php"))
                and json.loads(z.read("Application/app/composer.json"))["provide"]["surfacephp/surface"]
                == source.read("sdk-version").decode().strip() and b"Updated " in z.read("Application/app/app.php"),
                "Unexpected Studio demo runtime or missing edit")
    return digest(app)


def studio_deb(folder):
    result = load(folder / "observations.json")
    with zipfile.ZipFile(folder / "application.zip") as z:
        files = {name: member(z, "Application/" + name) for name in (
            "surface", "surface.bin", "app/app.php", "lib/plugins/libsurface_plugin_device.so")}
    require(re.fullmatch("[0-9a-f]{64}", result["deb"]) and result == dict(
        package="dev.surfacephp.app", version="1.0.0", deb=result["deb"], files=files,
        driver=digest(TESTS / "studio-browser.mjs"), test=digest(TESTS / "studio-browser.php")),
        "Different Studio DEB or browser test")
    return result


def runtime(z):
    info = json.loads(z.read("android/runtime.json"))
    data = z.read("android/runtime.zip")
    require(sha(data) == info["sha256"] and set(info["libraries"]) == set(RUNTIME_LIBRARIES),
            "Invalid packaged Android template")
    with io.BytesIO(data) as stream, zipfile.ZipFile(stream) as archive:
        require(sorted(archive.namelist()) == sorted(RUNTIME_LIBRARIES)
                and all(member(archive, p) == info["libraries"][p] for p in RUNTIME_LIBRARIES),
                "Unexpected runtime library set")
        return {p: compressed_member(stream, archive.getinfo(p)) for p in RUNTIME_LIBRARIES}


def launchers(folder, kit, sdk, packages, assets):
    """Verify the same APK bytes that ran, without publishing the debug launchers."""
    projects = {
        "go": ("go", sorted(set(packages) - {"admob", "dev-client"})),
        "dev": ("client", ["device", "force-update", "qr-scanner"]),
        "custom": ("custom", ["device", "force-update", "qr-scanner", "dev-client"]),
        "device": ("device", ["device"]),
    }
    builds = load(folder / "results.json")
    pins = load(ROOT / "scripts/component-versions.json")
    require(builds.keys() == projects.keys(), "Different Android build set")
    with zipfile.ZipFile(sdk) as z:
        libraries = runtime(z)
        builtin = member(z, "sdk/src/DevClient.php")
    with zipfile.ZipFile(kit / "catalog/packages" / f"dev-client-{pins['dev-client']}.zip") as z:
        custom = member(z, "src/DevClient.php")
    for name, (suffix, selected) in projects.items():
        build = builds[name]
        apk = folder / (name + ".apk")
        version = pins[{"go": "go", "custom": "dev-client"}.get(name, "sdk")]
        expected = {"surfacephp/" + k: packages[k]["version"] for k in selected}
        specs, _ = package_inventory(kit / "catalog", packages, selected)
        registry = {s["plugin"]: s["android"]["class"] for s in specs.values() if "android" in s}
        require(build["status"] == "PASS" and build["id"] == "dev.surfacephp." + suffix
                and build["versionName"] == version and build["versionCode"] == int(version_code(version))
                and build["packages"] == expected and build["native"] == ["device"] and build["registry"] == registry
                and digest(apk) == build["apkSha256"] and build["compressedRuntimeSha256"] == verify_runtime(apk, libraries),
                "Wrong launcher, package pins or runtime: " + name)
        with zipfile.ZipFile(apk) as z:
            names = z.namelist()
            require(len(set(names)) == len(names) and json.loads(z.read("assets/surface-plugins.json")) == registry
                    and build["dexCount"] == verify_dex(z, registry.values(), scanner="qr_scanner" in registry),
                    "Wrong APK registry or DEX")
            companions = {f"lib/{abi}/libsurface_plugin_device.so" for abi in ("arm64-v8a", "x86_64")}
            require({p for p in names if p.startswith("lib/") and not p.endswith("/")} == set(libraries) | companions
                    and all(member(z, p) == assets[p.replace("lib/", "android/", 1)] for p in companions),
                    "Wrong Android Device binary")
            root = "assets/surface-app/"
            project = root + "app/project/"
            if name in ("dev", "custom"):
                require(not any(p.startswith(project) for p in names) and root + "app/dev.php" in names
                        and member(z, root + "src/DevClient.php") == (custom if name == "custom" else builtin),
                        "Wrong Dev Client contents")
            else:
                source = ROOT / ("apps/surface-go" if name == "go" else "examples/device")
                for entry in (["app.php", "Servers.php"] if name == "go" else ["app.php"]):
                    require(member(z, project + entry) == digest(source / entry), "Different launcher PHP: " + name)
    return builds


def installed_case(case, build):
    require(case["status"] == "PASS" and case["exit"] == 0 and case["versionPinned"] is True
            and case.get("crash", False) is False and case["seconds"] > 0 and re.fullmatch(HEX, case["logSha256"])
            and all(case[k] == build[k] for k in ("apkSha256", "versionName", "versionCode")),
            "Device did not run the verified APK")


def emulator(folder, apps, builds, sdk, *, live=False):
    device = load(folder / "device/results.json")
    report = load(folder / "pairing/results.json")
    with zipfile.ZipFile(sdk) as z:
        require(report["sdk"] == z.read("sdk-version").decode().strip()
                and report["sdkSha256"] == member(z, "surface")
                and report["serverSha256"] == member(z, "preview-server.php"), "Different preview SDK")
    require(device["device"] == report["device"] and "x86_64" in report["device"]
            and device["host"] == report["host"] and report["host"].startswith("Linux-")
            and device["cases"].keys() == {"device"} and device["providerSha256"] is None
            and report["manifestSha256"] == digest(apps / "results.json")
            and report["testSha256"] == digest(TESTS / "android-pairing.php")
            and report["projectSha256"] == digest(TESTS / "runtime/pairing/app.php"), "Different emulator or test")
    single = device["cases"]["device"]
    installed_case(single, builds["device"])
    require(single["testSha256"] == digest(TESTS / "android-device.php")
            and single["command"][0] == "php" and single["command"][1].endswith("/tests/android-device.php")
            and single["command"][2:-1] == ["--serial", "emulator-5560", "--port", "5038", "--apk"]
            and single["command"][-1].endswith("/candidate/android/device.apk"), "Wrong Device test")
    expected = {client + "-" + method: client for client in ("go", "dev", "custom")
                for method in ("qr", "manual", "protocol")}
    require(report["cases"].keys() == expected.keys(), "Incomplete launcher coverage")
    def log(directory, case, *markers):
        if not live:
            return
        path = directory / "test.log"
        require(not path.is_symlink() and digest(path) == case["logSha256"], "Changed emulator log")
        lines = path.read_text(errors="replace").splitlines()
        require(all(lines.count(marker) == 1 for marker in markers), "Missing Android observation: " + directory.name)

    log(folder / "device/device", single, "Android native Device plugin test passed")
    for name, client in expected.items():
        case = report["cases"][name]
        require(case["crash"] is False, "Launcher crashed")
        installed_case(case, builds[client])
        if name.endswith("-protocol"):
            log(folder / "pairing" / name, case, "Incompatible server version diagnosed")
        else:
            log(folder / "pairing" / name, case,
                "Pairing, installed and missing plugin responses, interaction passed",
                "Reload, transport interruption and worker restart retained state; Home restored")
    return dict(device=report["device"], apk={k: v["apkSha256"] for k, v in builds.items()},
                pairing=sorted(expected), level="emulator")


def check(suite, commit, candidate, folder, *, live=False):
    kit = candidate / "release"
    profiles = folder / "profiles"
    report = load(profiles / "results.json")
    sdk, packages, assets = inventory(kit, report)
    receipt = load(folder / "input.json")
    require(re.fullmatch("[0-9a-f]{40}", commit) and receipt == dict(
        suite=suite, sha=commit, sdk=report["sdkSha256"], catalog=report["catalogs"][0]["sha256"],
        test=digest(TESTS / "ci-installed.sh")), "Different installed job")
    require(report["profileRunnerSha256"] == digest(TESTS / "acceptance_profiles.py"), "Stale profile test")
    result = dict(input=receipt, profiles=digest(profiles / "results.json"))
    logs = profiles if live else None
    if suite == "desktop":
        require(report["profiles"] == ["cli", "pairing"] and report["targets"] == ["linux"], "Wrong desktop profiles")
        verify_results(report, ["install", *("profile/" + name for name in (
            "cli", "cli-packages", "cli-versions", "cli-runtime", "preview-protocol", "preview-builtin",
            "preview-standalone", "go-launcher"))])
        result.update(cli=cli(report, logs=logs), pairing=pairing(report, kit / "catalog", sdk, logs=logs),
                      idle=idle(load(folder / "idle/observations.json"), sdk),
                      demo=studio(folder / "studio/application.zip", sdk, assets, packages),
                      deb=studio_deb(folder / "studio"))
        if live:
            require(digest(folder / "studio/application.deb") == result["deb"]["deb"], "Changed Studio DEB")
    else:
        require(suite == "android" and report["profiles"] == ["jvm"] and report["targets"] == ["android"],
                "Wrong mobile profiles")
        verify_results(report, ["install", "profile/jvm-plugins", "profile/jvm-admob"])
        apps = candidate / "android"
        builds = launchers(apps, kit, sdk, packages, assets)
        result.update(jvm=jvm(report, kit / "catalog", logs=logs), emulator=emulator(folder, apps, builds, sdk, live=live),
                      device=digest(folder / "device/results.json"), pairing=digest(folder / "pairing/results.json"))
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("suite", choices=["desktop", "android", "projects"])
    parser.add_argument("candidate", type=Path)
    parser.add_argument("--observations", type=Path)
    parser.add_argument("--sha")
    args = parser.parse_args()
    if args.suite == "projects":
        data = public_projects(args.candidate / "release", load(args.candidate / "plugins/results.json"))
        print("Verified public plugin projects:", data)
        return
    if not args.observations or not args.sha:
        parser.error("Pass the installed job directory and source commit")
    result = check(args.suite, args.sha, args.candidate, args.observations, live=True)
    path = args.observations / "verified.json"
    with path.open("x") as out:
        json.dump(result, out, sort_keys=True, indent=2)
        out.write("\n")
    print("Installed observations SHA-256:", digest(path))


if __name__ == "__main__":
    main()
