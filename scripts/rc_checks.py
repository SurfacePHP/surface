"""Confirm that a candidate commit passed both read-only public workflows."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import runpy
import subprocess as sp

from rc_artifacts import JOBS, REPO, REPO_ID, ROOT, WORKFLOW_ID, get, one, require


PHP_ID = 443651313
PHP_CHECKS = ("Run php tests/dev-client.php", "Check candidate launchers, native requests and packaging",
              "Run composer check")
PHP_JOBS = {f"phpunit ({version})": ("ubuntu-latest", PHP_CHECKS) for version in ("8.4", "8.5", "8.6")}
RUNNERS = {job: runner for job, runner, _ in JOBS.values()}
RUNNERS.update({"sdk / backend": "ubuntu-24.04", "sdk / runtime": "ubuntu-24.04"})
OPTIONAL = {"sdk / web-probes", "sdk / android-template / emulator", "apple / preview"}
CHECKS = {
    "source": ("Verify candidate pins and public sources",),
    "sdk / backend": ("Test backend", "Test installer archives, rollback and Unix link refusal",
                      "Check NSH bindings against pinned sources"),
    "sdk / runtime": ("Test embedded PHP, native callbacks and the HTTP server",
                      "Verify NSH GPU views on an Xvfb software renderer"),
    "sdk / linux-build": ("Build and validate plugins", "Build embedded SDK", "Inspect Linux runtime and watcher"),
    "sdk / android-template / build": ("Pin candidate APK version and QR scanner dependency",
                                        "Build counter APK", "Export dual-ABI Android SDK",
                                        "Match both ABIs to the original binaries, source PHP and exported template"),
    "sdk / linux": ("Test the Linux binaries from the release build", "Include and exercise the Android builder",
                    "Verify Surface Go bindings", "Assemble both Android Web runtimes", "Test CLI and updater",
                    "Test native runtime in Xvfb", "Exercise native service and class contracts",
                    "Stage public offline packages", "Package and test installation",
                    "Verify public plugins and build Android launchers", "Verify all public project commands and artifacts"),
    "sdk / windows": ("Verify cached archives and recovery before compiling the SDK",
                      "Test per-user setup, recovery, shortcuts and uninstall",
                      "Verify SDK rollback with persistent and transient Windows locks",
                      "Test Windows release DLLs", "Build SDK", "Preserve compiled SDK before packaging",
                      "Test embedded PHP CLI", "Package, install and remove a Windows application",
                      "Verify Authenticode with an ephemeral certificate",
                      "Package SDK and verify ZIP update and rollback",
                      "Verify offline installer, portable applications and DPAPI restart",
                      "Test native classes and animation in a Windows window"),
    "apple / macos": ("Test all signed macOS release libraries", "Build SDK",
                      "Verify Apple signing requirements and ad hoc macOS packaging",
                      "Launch native application", "Package SDK"),
    "apple / ios": ("Validate all iOS plugin sources before building the runtime", "Build iOS application",
                    "Verify iOS archive layout and reject simulator signatures for distribution",
                    "Launch iOS simulator application", "Package interactive counter using the simulator smoke runtime",
                    "Build and launch Surface Go on the iOS simulator",
                    "Test twelve Go operations, preview and stateful reload on iPhone and iPad"),
}
for target in ("arm64-v8a", "x86_64"):
    CHECKS[f"sdk / android-web ({target})"] = ("Build web PHP CLI and verify symbols",)
for suite in ("desktop", "android"):
    CHECKS[f"sdk / installed ({suite})"] = (
        "Test the installed SDK and launchers with only loopback networking",
        "Verify the installed observations against their SDK and logs",
    )
for target in ("macos", "ios"):
    CHECKS[f"apple-plugins ({target})"] = ("Probe Apple plugins on the hosted machine or disposable simulator",)


def pinned_source(directory, commit):
    require(re.fullmatch("[0-9a-f]{40}", commit), "Supply the full candidate commit")

    def git(*args):
        return sp.check_output(["git", "-C", directory, "--no-replace-objects", *args])

    ref = git("symbolic-ref", "--short", "HEAD").decode().strip()
    require(git("rev-parse", "--verify", "HEAD^{commit}").decode().strip() == commit, "Source HEAD changed")
    tree = git("rev-parse", "--verify", commit + "^{tree}").decode().strip()
    pins = json.loads(git("show", commit + ":scripts/component-versions.json"))
    roots = git("ls-tree", "--name-only", commit + ":plugins").decode().splitlines()
    validate = runpy.run_path(str(ROOT / "scripts/rc-source.py"))["validate"]
    version = validate(ref, pins, roots)
    require(pins == json.loads((ROOT / "scripts/component-versions.json").read_bytes()), "Stale local version pins")
    return dict(repository=REPO, repository_id=REPO_ID, sha=commit, tree=tree, branch=ref, version=version)


def verify_run(source, run_id, run, jobs, *, php=False):
    """A successful workflow alone can contain skipped or conditionally absent checks."""
    name, workflow_id = ("php-tests", PHP_ID) if php else ("rc", WORKFLOW_ID)
    require(type(run_id) is int and run_id > 0 and run["id"] == run_id
            and run["workflow_id"] == workflow_id and run["path"] == f".github/workflows/{name}.yml"
            and run["status"] == "completed" and run["conclusion"] == "success"
            and run["head_sha"] == run["head_commit"]["id"] == source["sha"]
            and run["head_commit"]["tree_id"] == source["tree"] and run["event"] == "push"
            and run["head_branch"] == source["branch"] and run["run_attempt"] > 0, "Unverified " + name + " run")
    for field in ("repository", "head_repository"):
        repo = run[field]
        require(repo["id"] == REPO_ID and repo["full_name"] == REPO and repo["private"] is False,
                "Expected the public source repository")
    require(RUNNERS.keys() == CHECKS.keys(), "Missing candidate job policy")
    required = PHP_JOBS if php else {k: (RUNNERS[k], v) for k, v in CHECKS.items()}
    allowed = set(required) if php else set(required) | OPTIONAL
    actual = {j["name"] for j in jobs}
    require(len(actual) == len(jobs) == len({j["id"] for j in jobs})
            and required.keys() <= actual <= allowed, "Missing, duplicate or unexpected workflow jobs")
    proof = {}
    for job in jobs:
        key = job["name"]
        require(job["run_id"] == run_id and job["head_sha"] == source["sha"] and job["status"] == "completed"
                and 0 < job["run_attempt"] <= run["run_attempt"], "Job outside this workflow: " + key)
        if key not in required:
            require(job["conclusion"] == "skipped", "Unexpected optional job: " + key)
            continue
        runner, steps = required[key]
        require(job["labels"] == [runner] and job["runner_group_id"] == 0
                and job["runner_group_name"] == "GitHub Actions" and job["conclusion"] == "success",
                "Expected a passing GitHub-hosted job: " + key)
        for step in steps:
            item = one(job["steps"], step)
            require(item["status"] == "completed" and item["conclusion"] == "success", "Failed or skipped: " + step)
        proof[key] = {k: job[k] for k in ("id", "run_attempt", "started_at", "completed_at", "conclusion")}
        proof[key].update(runner=runner, checks=list(steps))
    return dict(id=run_id, workflow=workflow_id, attempt=run["run_attempt"], jobs=proof)


def fetch(source, run_id, *, php=False):
    endpoint = f"runs/{run_id}"
    run = get(endpoint)
    jobs = get(endpoint + "/jobs?filter=latest&per_page=100")
    require(jobs["total_count"] == len(jobs["jobs"]), "Incomplete job inventory")
    return verify_run(source, run_id, run, jobs["jobs"], php=php)


def check(source, php_run, rc_run=None):
    result = dict(schema=1, source=source, php=fetch(source, php_run, php=True))
    if rc_run:
        result["candidate"] = fetch(source, rc_run)
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path, help="Reviewed public Git checkout or snapshot")
    parser.add_argument("sha")
    parser.add_argument("--php", type=int, required=True)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--rc", type=int)
    mode.add_argument("--php-only", action="store_true", help="Record PHP evidence while native builds are running")
    parser.add_argument("--report", required=True, type=Path)
    args = parser.parse_args()
    os.umask(0o077)
    require(args.php > 0 and (args.php_only or args.rc > 0), "Invalid workflow ID")
    source = pinned_source(args.source, args.sha)
    result = check(source, args.php, args.rc)
    raw = (json.dumps(result, indent=2, sort_keys=True) + "\n").encode()
    with args.report.open("xb") as file:
        file.write(raw)
    print(source["sha"], len(result["php"]["jobs"]), "PHP jobs;",
          len(result.get("candidate", {}).get("jobs", {})), "native workflow jobs")
    print("Workflow report SHA-256:", hashlib.sha256(raw).hexdigest())


if __name__ == "__main__":
    main()
