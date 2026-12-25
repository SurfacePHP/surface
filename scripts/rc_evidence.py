"""Check public candidate reports against the tested sources and delivered files."""
from collections import Counter
import hashlib
import json
from pathlib import Path, PurePosixPath
import plistlib
import re
import runpy
import subprocess as sp
import sys
import zipfile

from rc_artifacts import ROOT, digest, require


TESTS = ROOT / "tests"
sys.path.insert(0, str(TESTS))
HEX = r"[0-9a-f]{64}"


def load(path):
    return json.loads(path.read_bytes())


def sha(data):
    return hashlib.sha256(data).hexdigest()


def source_hashes(path, windows=False):
    data = path.read_bytes()
    values = {sha(data)}
    if windows and b"\0" not in data:
        # A Windows checkout may convert LF to CRLF, including in .ps1 files.
        values.add(sha(data.replace(b"\r\n", b"\n").replace(b"\n", b"\r\n")))
    return values


def verify_checkout(snapshot, commit, names):
    """The local verifier may have newer files. Compare only the inputs of this observation."""
    names = sorted(set(names))
    require(names and re.fullmatch(r"[0-9a-f]{40}", commit), "Missing source identity")
    raw = sp.check_output(["git", "-C", snapshot, "--no-replace-objects", "ls-tree", "-rz",
                           commit, "--", *names])
    checked = {}
    for row in raw.rstrip(b"\0").split(b"\0"):
        meta, name = row.decode().split("\t", 1)
        mode, kind, blob = meta.split()
        path = ROOT / name
        require(name in names and mode in ("100644", "100755") and kind == "blob" and path.is_file()
                and not path.is_symlink() and path.resolve().is_relative_to(ROOT), "Wrong source file: " + name)
        data = path.read_bytes()
        require(hashlib.sha1(f"blob {len(data)}\0".encode() + data).hexdigest() == blob, "Stale source: " + name)
        checked[name] = sha(data)
    require(checked.keys() == set(names), "Missing input in candidate Git tree")
    return checked


def apple_sources(report, target):
    """Match hosted absolute filenames by their path under the same checkout root."""
    plugins = PurePosixPath(report["source"]["directory"])
    require(plugins.is_absolute() and plugins.name == "plugins" and ".." not in plugins.parts,
            "Expected a checkout plugin directory")
    root = plugins.parent
    tools = runpy.run_path(str(TESTS / (target + "-probes.py")))
    files = {}

    def match(hosted, current):
        local = {Path(k).relative_to(ROOT).as_posix(): v for k, v in current.items()}
        require(hosted == {str(root / name): value for name, value in local.items()}, "Different Apple probe inputs")
        files.update(local)

    if target == "ios":
        current = {}
        tools["inputs"](ROOT / "plugins", current)
        match(report["inputSha256"], current["inputSha256"])
        require(report["packages"] == list(tools["PACKAGES"]), "Incomplete iOS plugin set")
    else:
        inputs = {p.name: digest(p) for p in (TESTS / "macos-probes.m", TESTS / "macos-probes.py",
                                              TESTS / "apple_probe_sources.py")}
        require(report["inputs"] == inputs and report["cases"].keys() == set(tools["PACKAGES"]),
                "Changed macOS probe or plugin set")
        files.update({"tests/" + name: value for name, value in inputs.items()})
        for slug, case in report["cases"].items():
            match(case["sources"], tools["inputs"](ROOT / "plugins", slug))
    return files


def simulator_build(report, commands, bundle):
    """Tie simulator keychain checks to the installed binary, linker inputs and ad hoc signature."""
    probe = runpy.run_path(str(TESTS / "ios-probes.py"))
    build = report["build"]
    base = PurePosixPath(bundle)
    xml, der = map(str, probe["entitlement_files"](base.parent))
    binary = str(base / "Probe")
    require(base.name == "Probe.app" and base.is_absolute() and ".." not in base.parts
            and build["architecture"] == "arm64" and build["platform"] == "IOSSIMULATOR"
            and build["executable"] == report["executable"]
            and build["xml"] == sha(probe["simulator_entitlements"]()) and re.fullmatch(HEX, build["der"])
            and build["info"] == sha(plistlib.dumps(probe["simulator_info"](report["sdk"]))),
            "Unexpected simulator binary or entitlement metadata")
    compiles = [c for c in commands if c[:4] == ["xcrun", "--sdk", "iphonesimulator", "clang"]]
    suffix = [*probe["entitlement_args"](xml, der), "-o", binary]
    require(len(compiles) == 1 and compiles[0][4:6] == ["-target", "arm64-apple-ios17.0-simulator"]
            and compiles[0][-len(suffix):] == suffix, "Unexpected simulator linker options")
    required = [
        [probe["DERQ"], "query", "-f", "xml", "-i", xml, "-o", der, "--raw"],
        compiles[0],
        ["codesign", "--force", "--sign", "-", bundle],
        ["codesign", "--verify", "--strict", bundle],
        ["xcrun", "lipo", binary, "-verify_arch", "arm64"],
        ["xcrun", "vtool", "-show-build", binary],
    ]
    require([c for c in commands if c[0] in ("codesign", probe["DERQ"]) or c in required] == required
            and commands.index(required[-1]) < next(i for i, c in enumerate(commands)
                                                     if c[:3] == ["xcrun", "simctl", "install"]),
            "Simulator packaging or signature checks incomplete")
    return build


def apple(report, target, *, libraries=None):
    """These exercise the native ABI directly; they do not assert PHP API coverage."""
    require(target in ("ios", "macos") and report["status"] == "PASS" and report["host"].startswith("macOS-")
            and "arm64" in report["host"], "Expected a passing native Apple report")
    files = apple_sources(report, target)
    details = dict(target=target, host=report["host"], inputs=files, level=report["level"])
    if target == "ios":
        import ios_simulator
        device = report["created"]
        stages = ("grant", "revoke", "grant-again")
        require(libraries is None and report["level"] == "emulator" and report["stages"] == dict.fromkeys(stages, "PASS")
                and re.fullmatch(ios_simulator.UDID, device)
                and report["deleted"] == device and re.fullmatch(HEX, report["executable"])
                and report["xcode"].startswith("Xcode ") and ".iOS-" in report["runtime"]
                and ".iPhone-" in report["model"], "Invalid simulator lifecycle or installed executable")
        commands = report["commands"]
        require(len(report["seconds"]) == len(commands) and all(v >= 0 for v in report["seconds"])
                and commands.count(ios_simulator.SDK_COMMAND) == 1
                and ios_simulator.runtime([report["runtime"]], report["sdk"]) == report["runtime"]
                and report["launches"].keys() == set(stages),
                "Incomplete simulator log")
        for items in report["launches"].values():
            require(1 <= len(items) <= 1 + len(ios_simulator.RETRY_DELAYS) and items[-1]["exit"] == 0
                    and type(items[-1]["pid"]) is int and items[-1]["pid"] > 0
                    and all(prev == {"exit": 1, "denied": True} for prev in items[:-1]),
                    "Unverified simulator launch or retry")
        actions = [c[2:] for c in commands if c[:2] == ["xcrun", "simctl"]]
        require([c[0] for c in actions] == [
            "list", "create", "bootstatus", "install", "get_app_container",
            "privacy", "location", "launch", "get_app_container", "terminate",
            "privacy", "launch", "get_app_container", "terminate",
            "privacy", "location", "launch", "get_app_container", "terminate", "shutdown", "delete",
        ] and all(c[1] == device for c in actions[2:]), "Different simulator or missing command")
        bundle = "dev.surfacephp.probes"
        require(actions[1][2:] == [report["model"], report["runtime"]]
                and [c for c in commands if c[:3] == ["codesign", "--verify", "--strict"]] ==
                [["codesign", "--verify", "--strict", actions[3][2]]]
                and [c[2:] for c in actions if c[0] == "get_app_container"] ==
                [[bundle, "app"]] + [[bundle, "data"]] * 3
                and [c[2:] for c in actions if c[0] == "terminate"] == [[bundle]] * 3
                and [c[2:] for c in actions if c[0] == "launch"] == [[bundle, stage] for stage in stages]
                and [c[2:] for c in actions if c[0] == "privacy"] ==
                [[op, "location", bundle] for op in ("grant", "revoke", "grant")]
                and [c[2:] for c in actions if c[0] == "location"] == [["set", "52.5200,13.4050"]] * 2,
                "Wrong permission or location input")
        build = simulator_build(report, commands, actions[3][2])
        return dict(details, level="emulator/ABI", packages=report["packages"], simulator=report["runtime"], build=build,
                    sdk=report["sdk"], launches=report["launches"],
                    model=report["model"], compiler=report["xcode"], stages=list(stages), binary=report["executable"])

    require(report["level"] == "runtime/ABI" and report["compiler"].startswith("Apple clang version ")
            and re.fullmatch(HEX, report["probeSha256"]), "Unverified macOS probe")
    totals, records = Counter(), {}
    for name, case in report["cases"].items():
        stages = ["abi"]
        if name == "secure-storage" and libraries is None:
            stages += ["create", "isolated", "read", "cleanup"]
            require(re.fullmatch(r"dev\.surfacephp\.probe\.[a-f0-9]{32}\.surface\.secure-storage",
                                 case["testService"]), "Keychain service is not isolated")
        require(case["status"] == "PASS" and list(case["observations"]) == stages
                and re.fullmatch(HEX, case["librarySha256"]), "Missing macOS observation: " + name)
        identifier = name.replace("-", "_")
        lib = f"libsurface_plugin_{identifier}.dylib"
        if libraries is not None:
            require(libraries["macos/arm64/" + lib] == case["librarySha256"], "Wrong signed macOS library")
        commands = case["commands"]
        checks = [c for c in commands if c[:3] == ["codesign", "--verify", "--strict"]]
        require(len(checks) == 1 and PurePosixPath(checks[0][-1]).name == lib
                and [c[1:] for c in commands[-len(stages):]] == [[checks[0][-1], identifier, s] for s in stages],
                "Unexpected macOS probe invocation: " + name)
        counts = {}
        for stage, line in case["observations"].items():
            match = re.fullmatch(r"PASS ([1-9]\d*) operations, ([1-9]\d*) handles, ([1-9]\d*) replies freed", line)
            require(match, "Invalid ABI results: " + name)
            operations, handles, replies = map(int, match.groups())
            require(2 <= handles <= operations < replies, "Impossible ABI counters: " + name)
            counts[stage] = dict(operations=operations, handles=handles, replies=replies)
            if stage == "abi":
                totals.update(counts[stage])
        records[name] = dict(library=case["librarySha256"], counts=counts)
    return dict(details, compiler=report["compiler"], packages=sorted(records), cases=records,
                abi=dict(totals), keychain=libraries is None)


def desktop_abi(folder, system, assets, version):
    report = load(folder / "abi.json")
    windows = system == "windows"
    require(report["sdk"] == version and report["status"] == "PASS" and report["level"] == "runtime/ABI"
            and report["system"] == system and report["test"] in source_hashes(TESTS / "desktop-probes.py", windows)
            and report["abi"] in source_hashes(TESTS / "package-abi.py", windows), "Wrong desktop test, SDK or host")
    root = {"linux": "linux/", "windows": "windows/x64/", "macos": "macos/arm64/"}[system]
    prefix, suffix = ("", ".dll") if windows else ("lib", ".so" if system == "linux" else ".dylib")
    pins = load(ROOT / "scripts/component-versions.json")
    expected = {}
    for slug in pins["plugins"]:
        path = ROOT / "plugins" / slug / "composer.json"
        meta = load(path)["extra"]["surfacephp"]
        if "plugin" not in meta or system not in meta.get("desktopPlatforms", [system]):
            continue
        case = report["cases"][slug]
        name = prefix + "surface_plugin_" + slug.replace("-", "_") + suffix
        require(case["file"] == name and case["manifest"] in source_hashes(path, windows)
                and case["status"] == "PASS" and re.fullmatch(HEX, case["sha256"]),
                "Different plugin or failed ABI: " + slug)
        expected[root + name] = case["sha256"]
    require(len(expected) == len(report["cases"]) == 22 and
            expected == {k: v for k, v in assets.items() if k.startswith(root)}, "Incomplete desktop library set")
    result = dict(host=report["host"], level=report["level"], packages=sorted(report["cases"]))
    if system == "macos":
        objc = folder / "abi.objc.json"
        require(digest(objc) == report["objc"], "Changed Objective-C evidence")
        result["objc"] = apple(load(objc), system, libraries=assets)
    return result


def windows_runtime(report, sdk, assets):
    """Only the portable fixture reaches Device and Secure Storage through PHP."""
    expected = {
        "counter": "Count: 2", "extensions": "SQLite result: 42", "device": "Device: windows",
        "create": "Storage result: Created", "isolated": "Storage result: Isolated",
        "restart-and-remove": "Storage result: Removed", "absent": "Storage result: Isolated",
    }
    require(report["level"] == "runtime" and report["status"] == "PASS" and report["sdk"].lower() == digest(sdk)
            and report["storage"].lower() == assets["windows/x64/surface_plugin_secure_storage.dll"]
            and report["script"].lower() in source_hashes(TESTS / "windows-kit.ps1", True)
            and report["fixture"].lower() in source_hashes(TESTS / "runtime/secure-storage/app.php", True)
            and [row["case"] for row in report["cases"]] == list(expected), "Wrong Windows runtime inputs or cases")
    with zipfile.ZipFile(sdk) as z:
        runners = {sha(z.read(name)) for name in ("surface-core.exe", "surface-app.exe")}
    for case in report["cases"]:
        require(case["status"] == "PASS" and case["expected"] == expected[case["case"]]
                and case["executable"].lower() in runners and re.fullmatch(HEX, case["log"].lower()),
                "Unexpected Windows result: " + case["case"])
    return dict(host=report["host"], level=report["level"], cases=list(expected), sdk=report["sdk"].lower())


def checked_commands(row):
    require(row["status"] == "PASS" and row["commands"], "Missing successful commands")
    for cmd in row["commands"]:
        require(cmd["argv"] and type(cmd["exit"]) is int and not cmd.get("interrupted")
                and (cmd["exit"] > 0 if cmd.get("expectedError") else cmd["exit"] == 0)
                and re.fullmatch(HEX, cmd["stdoutSha256"]), "Failed, interrupted or missing command")


def package_inventory(catalog, packages, names):
    """Read the actual archives the runner mirrored, including non-PHP files."""
    entries = {}
    count = 0
    for name in names:
        require(re.fullmatch("[a-z][a-z0-9-]*", name), "Invalid package slug")
        item = packages[name]
        path = catalog / "packages" / f"{name}-{item['version']}.zip"
        require(path.parent == catalog / "packages" and not path.is_symlink()
                and digest(path) == item["sha256"], "Wrong package archive: " + name)
        with zipfile.ZipFile(path) as z:
            manifest = json.loads(z.read("composer.json"))
            require(len(z.namelist()) == len(set(z.namelist())) and manifest["name"] == "surfacephp/" + name
                    and manifest["version"] == item["version"], "Wrong Composer package: " + name)
            if name == "dev-client":
                require("surfacephp" not in manifest.get("extra", {}), "Unexpected Dev Client plugin registration")
                entries[name] = {}
            else:
                entries[name] = manifest["extra"]["surfacephp"]
            count += len(z.namelist())
    return entries, count


def check_installation(install, entries, count):
    features = sorted({feature for meta in entries.values() for feature in meta.get("features", ())})
    require(install["packages"] == sorted(entries) and install["features"] == features
            and install["fixtureSha256"] == digest(TESTS / "runtime/package/app.php")
            and install["verifiedFiles"] == count, "Incomplete Composer installation")


def profile_project(report, row, name, packages, *, features=True):
    """Check the materialized project used by the launcher or JVM process."""
    cli = report["tests"]["install"]["commands"][1]["argv"][0]
    sdk = PurePosixPath(cli).parent
    project = str(sdk.parent / name)
    expected = [([cli, "new", project], str(sdk.parent)), ([cli, "plugin", "add", *packages], project)]
    if features:
        expected.append(([str(sdk / "php.bin"), "-n", str(sdk / "plugins.php"), "features", project], str(sdk.parent)))
    require([(c["argv"], c["cwd"]) for c in row["commands"] if "log" not in c] == expected
            and not any("log" in c for c in row["commands"][:len(expected)]), "Wrong profile project: " + name)
    return PurePosixPath(project)


def go_launch(row, packages, sdk, catalog):
    source = ROOT / "apps/surface-go"
    require(row["goSources"] == {key: digest(source / key) for key in ("app.php", "Servers.php", "tests/launcher.php")},
            "Stale Go launcher sources")
    manifest = load(source / "composer.json")
    versions = {name.split("/")[1]: version for name, version in manifest["require"].items()
                if name.startswith("surfacephp/")}
    require(len(versions) == 33 and "admob" not in versions and "dev-client" not in versions
            and manifest["provide"]["surfacephp/surface"] == sdk
            and versions == {name: packages[name]["version"] for name in packages if name not in {"dev-client", "admob"}},
            "Different Go catalog or SDK")
    check_installation(row["installation"], *package_inventory(catalog, packages, versions))
    inputs = [value for key, value in row["inputs"].items() if key.endswith("/Go/tests/launcher.php")]
    require(inputs == [row["goSources"]["tests/launcher.php"]], "Wrong Go test script")
    return versions


def pairing(report, catalog, sdk, *, logs=None):
    """Bind both Dev Clients, preview and Go to the same tested installation."""
    rows = report["tests"]
    packages = {key.removeprefix("surfacephp/"): value
                for key, value in load(catalog / "catalog.json")["packages"].items()}
    require(len(packages) == 35 and digest(catalog / "catalog.json") == report["catalogs"][0]["sha256"]
            and digest(sdk) == report["sdkSha256"], "Different pairing SDK or catalog")
    client = packages["dev-client"]
    path = catalog / "packages" / f"dev-client-{client['version']}.zip"
    require(digest(path) == client["sha256"], "Different Dev Client archive")
    with zipfile.ZipFile(path) as z:
        custom = sha(z.read("src/DevClient.php"))
    with zipfile.ZipFile(sdk) as z:
        autoload = sha(z.read("sdk/autoload.php"))
        require(z.read("sdk-version").decode().strip() == report["version"]
                and sha(z.read("surface")) == rows["install"]["cliSha256"]
                and sha(z.read("sdk/src/DevClient.php")) == digest(ROOT / "src/DevClient.php"),
                "Different embedded launcher")
    markers = {
        "preview-protocol": {"preview-protocol": "Preview protocol, authentication and reload passed"},
        "go-launcher": {"go-launcher": "Launcher checks passed"},
    }
    for name in ("builtin", "standalone"):
        row = rows["profile/preview-" + name]
        require(row.get("launcher") == (client if name == "standalone" else None), "Wrong launcher selection")
        for suffix, expected in (("/sdk/autoload.php", [autoload]),
                                 ("/vendor/surfacephp/dev-client/src/DevClient.php",
                                  [custom] if name == "standalone" else [])):
            require([h for k, h in row["inputs"].items() if k.endswith(suffix)] == expected,
                    "Different installed launcher input: " + name)
        markers["preview-" + name] = {
            name + "-codes": "18/18 launcher checks passed",
            name + "-connection": "Dev Client pairing, native permissions, request dispatch, hot reload and Home passed",
        }
    verified = {}
    for name, files in markers.items():
        row = rows["profile/" + name]
        checked_commands(row)
        require(row["level"] == ("runtime" if name == "preview-protocol" else "runtime/mock"),
                "Wrong pairing observation level")
        required = ["loopback-only.sh"]
        if name == "preview-protocol":
            required += ["preview-protocol.php"]
        elif name != "go-launcher":
            required += ["dev-client.php", "launcher-pairing.php"]
        for script in required:
            require([h for k, h in row["inputs"].items() if k.endswith("/tests/" + script)] ==
                    [digest(TESTS / script)], "Stale pairing input: " + script)
        commands = [cmd for cmd in row["commands"] if "log" in cmd]
        require([cmd["log"] for cmd in commands] == ["profiles/" + k + ".log" for k in files],
                "Incomplete pairing log list")
        install = PurePosixPath(rows["install"]["commands"][1]["argv"][0]).parent
        if name == "go-launcher":
            project = profile_project(report, row, "Go", sorted(set(packages) - {"admob", "dev-client"}))
            expected = [[str(project / "tests/launcher.php")]]
        elif name == "preview-protocol":
            expected = [["preview-protocol.php", str(install / "surface")]]
        else:
            extra = []
            if name == "preview-standalone":
                project = profile_project(report, row, "Launcher", ["dev-client"], features=False)
                extra = [str(project / "vendor/surfacephp/dev-client/src/DevClient.php")]
            expected = [["launcher-pairing.php", str(install / "sdk/autoload.php"), *extra],
                        ["dev-client.php", str(install), *extra]]
        if name in {"preview-builtin", "preview-protocol"}:
            require(commands == row["commands"], "Unexpected pairing preparation")
        for cmd, (script, *args) in zip(commands, expected, strict=True):
            tools = PurePosixPath(cmd["cwd"]) / "tests"
            require(cmd["argv"] == ["bash", str(tools / "loopback-only.sh"), "php", str(tools / script), *args],
                    "Wrong launcher script or installation: " + name)
        for cmd, marker in zip(commands, files.values(), strict=True):
            if logs is not None:
                log = logs / cmd["log"]
                require(not log.is_symlink() and digest(log) == cmd["stdoutSha256"], "Different launcher output")
                lines = log.read_text().splitlines()
                require(lines.count(marker) == 1, "Missing launcher result")
                if cmd["log"].endswith("-connection.log"):
                    require(lines.count("Plugin result recovered before delivery, after acknowledgement loss and after "
                                        "worker restart") == 1, "Missing recovery result")
            verified[cmd["log"]] = cmd["stdoutSha256"]
    go = go_launch(rows["profile/go-launcher"], packages, report["version"], catalog)
    return dict(go=go, launcher=client["sha256"], logs=verified)


def jvm(report, catalog, *, logs=None):
    """Validate provider tests separately from the installed emulator cases."""
    callbacks = runpy.run_path(str(TESTS / "android-callbacks.py"))
    api = runpy.run_path(str(TESTS / "acceptance_profiles.py"))
    require(digest(catalog / "catalog.json") == report["catalogs"][0]["sha256"], "Different JVM catalog")
    pins = {key.removeprefix("surfacephp/"): value
            for key, value in load(catalog / "catalog.json")["packages"].items()}
    checked = {}
    for name, packages in (("jvm-plugins", sorted(callbacks["PACKAGES"])), ("jvm-admob", ["admob"])):
        row = report["tests"]["profile/" + name]
        checked_commands(row)
        plugin = name == "jvm-plugins"
        script = TESTS / ("android-callbacks.py" if plugin else "admob-callbacks.py")
        test = TESTS / ("AndroidCallbacks.java" if plugin else "AdMobCallbacks.java")
        commands = [cmd for cmd in row["commands"] if "log" in cmd]
        check_installation(row["installation"], *package_inventory(catalog, pins, packages))
        require(row["level"] == "unit/mock" and row["packages"] == row["installation"]["packages"] == packages
                and row["installation"]["fixtureSha256"] == digest(TESTS / "runtime/package/app.php")
                and len(commands) == 1 and commands[0]["log"] == f"profiles/{name}.log"
                and [v for k, v in row["inputs"].items() if k.endswith("/tests/" + script.name)] == [digest(script)],
                "Missing or mismatched JVM test: " + name)
        project = profile_project(report, row, name, packages)
        command = commands[0]
        tools = PurePosixPath(command["cwd"]) / "tests"
        argv = command["argv"]
        require(len(argv) == (11 if plugin else 6) and argv[:2] == ["bash", str(tools / "loopback-only.sh")]
                and re.fullmatch(r"python(?:3(?:\.\d+)?)?", PurePosixPath(argv[2]).name)
                and argv[3] == str(tools / script.name) and argv[-2:] == ["--source", str(project / "vendor/surfacephp")]
                and row["inputs"] == {argv[1]: digest(TESTS / "loopback-only.sh"), argv[3]: digest(script)},
                "Wrong JVM runner or installed source: " + name)
        if plugin:
            sdk = PurePosixPath(report["tests"]["install"]["commands"][1]["argv"][0]).parent
            require(PurePosixPath(argv[4]).is_absolute() and argv[5] == "--sdk" and PurePosixPath(argv[6]).is_absolute()
                    and argv[7:9] == ["--zxing", str(sdk / "android/zxing-core-3.5.3.jar")]
                    and row["androidJsonSha256"] == callbacks["JSON_SHA"] and row["zxingSha256"] == callbacks["ZXING_SHA"]
                    and row["calls"] == row["completions"] > 0 and
                    row["scenarios"] == len(re.findall(r'^\s*scenario\("([^"]+)"', test.read_text(), re.M)),
                    "Wrong JVM dependencies or incomplete callbacks")
        else:
            require(row["calls"] == row["completions"] == 34, "Wrong AdMob callback count")
        if logs is not None:
            path = logs / commands[0]["log"]
            require(not path.is_symlink() and digest(path) == commands[0]["stdoutSha256"], "Different JVM output")
            text = path.read_text()
            sources = [script, test, ROOT / "platform/android/SurfacePlugin.java"]
            for slug in packages:
                files = sorted((ROOT / "plugins" / slug / "android").rglob("*.java"))
                require(files, "Missing Java sources: " + slug)
                sources.extend(files)
            require(Counter(p.name + " " + digest(p) for p in sources) <= Counter(text.splitlines()),
                    "Stale installed JVM test input")
            if plugin:
                counts = api["jvm_counts"](text, test.read_text())
                require(counts == {key: row[key] for key in counts} and callbacks["JSON_SHA"] in text
                        and callbacks["ZXING_SHA"] in text, "JVM results do not match the log")
            else:
                require("34 AdMob operations, exactly one completion each, no pending deadlines" in text,
                        "Missing AdMob result")
        checked[name] = dict(packages=packages, calls=row["calls"], log=commands[0]["stdoutSha256"])
    return checked


def cli(report, *, logs=None):
    patterns = {
        "cli": ("cli.sh", "CLI smoke tests passed"),
        "cli-packages": ("local-plugins.php",
                         "Offline catalog, Composer versions, edit protection, state migration, removal and recovery passed"),
        "cli-versions": ("local-version-guard.php", None),
        "cli-runtime": ("linux-runtime.py", "Verified ELF dependencies, stripping and Web marker. Packed relocations:"),
    }
    guards = ("sdk: sync", "sdk: remove clipboard", "sdk: add files", "sdk: update", "sdk: update --dry-run",
              "package: add device", "package: add surfacephp/device", "lock: sync", "lock: add device",
              "lock: remove clipboard")
    checked = {}
    for name, (script, marker) in patterns.items():
        row = report["tests"]["profile/" + name]
        checked_commands(row)
        command, = row["commands"]
        argv = command["argv"]
        interpreter = {"sh": "bash", "php": "php"}.get(script.split(".")[-1])
        require(row["level"] == "runtime" and command["log"] == f"profiles/{name}.log"
                and len(argv) == 5 and argv[0] == "bash" and argv[1].endswith("/tests/loopback-only.sh")
                and (argv[2] == interpreter if interpreter else
                     re.fullmatch(r"python(?:3(?:\.\d+)?)?", PurePosixPath(argv[2]).name))
                and argv[3].endswith("/tests/" + script)
                and argv[4] == report["tests"]["install"]["commands"][1]["argv"][0]
                and row["inputs"] == {argv[1]: digest(TESTS / "loopback-only.sh"), argv[3]: digest(TESTS / script)},
                "Different CLI script or installation: " + name)
        if logs is not None:
            path = logs / command["log"]
            require(not path.is_symlink() and digest(path) == command["stdoutSha256"], "Changed CLI log")
            lines = path.read_text().splitlines()
            if marker:
                require(sum(line.startswith(marker) for line in lines) == 1, "Missing CLI result: " + name)
            else:
                # Composer writes the initial installation progress to stderr;
                # capture() preserves it in the same log as the assertions.
                results = [line for line in lines if line.startswith(("PASS ", "FAIL "))]
                require(lines[-len(guards):] == results == ["PASS " + case for case in guards],
                        "Missing or conflicting downgrade rejection")
        checked[name] = command["stdoutSha256"]
    return checked
