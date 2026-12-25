"""Download one verified public release-candidate artifact to a fresh directory."""
import argparse
from datetime import datetime
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import runpy
import shutil
import stat
import subprocess as sp
import tarfile
import tempfile
import zipfile


ROOT = Path(__file__).resolve().parents[1]
REPO = "SurfacePHP/surface"
REPO_ID = 1486497706
WORKFLOW_ID = 468184542
JOBS = {
    "rc-catalog": ("source", "ubuntu-24.04", "catalog.tar"),
    "rc-web-arm64-v8a": ("sdk / android-web (arm64-v8a)", "ubuntu-24.04", "web-cli.tar"),
    "rc-web-x86_64": ("sdk / android-web (x86_64)", "ubuntu-24.04", "web-cli.tar"),
    "linux-build": ("sdk / linux-build", "ubuntu-24.04", "linux-build.tar"),
    "android-template": ("sdk / android-template / build", "ubuntu-24.04", "android-template.tar"),
    "android-apks": ("sdk / android-template / build", "ubuntu-24.04", None),
    "linux-sdk": ("sdk / linux", "ubuntu-24.04", None),
    "rc-installed-android": ("sdk / installed (android)", "ubuntu-24.04", None),
    "rc-installed-desktop": ("sdk / installed (desktop)", "ubuntu-24.04", None),
    "windows-unpackaged": ("sdk / windows", "windows-2022", None),
    "windows-sdk": ("sdk / windows", "windows-2022", None),
    "macos-native-smoke": ("apple / macos", "macos-15", None),
    "ios-native-smoke": ("apple / ios", "macos-15", None),
    "rc-ios-probes": ("apple-plugins (ios)", "macos-15", None),
    "rc-macos-probes": ("apple-plugins (macos)", "macos-15", None),
}
LIMIT = 2 << 30


def require(ok, reason):
    if not ok:
        raise ValueError(reason)


def digest(path):
    with path.open("rb") as file:
        return hashlib.file_digest(file, "sha256").hexdigest()


def api(endpoint, **options):
    return sp.run(["gh", "api", "--hostname", "github.com", "--allow-escape-sequences",
                   f"repos/{REPO}/actions/{endpoint}"],
                  check=True, timeout=600, **options)


def get(endpoint):
    return json.loads(api(endpoint, stdout=sp.PIPE).stdout)


def one(records, name):
    matches = [item for item in records if item["name"] == name]
    require(len(matches) == 1, "Expected exactly one " + name)
    return matches[0]


def metadata(run, sha, name, workflow, jobs, artifacts, pins):
    branch = workflow["head_branch"]
    validate = runpy.run_path(str(ROOT / "scripts/rc-source.py"))["validate"]
    validate(branch, pins, pins["plugins"])
    require(run > 0 and re.fullmatch("[0-9a-f]{40}", sha), "Expected commit SHA and numeric run ID")
    for field in ("repository", "head_repository"):
        repo = workflow[field]
        require(repo["id"] == REPO_ID and repo["full_name"] == REPO and repo["private"] is False,
                "Wrong source repository")
    require(workflow["id"] == run and workflow["path"] == ".github/workflows/rc.yml"
            and workflow["workflow_id"] == WORKFLOW_ID and workflow["event"] == "push"
            and workflow["head_sha"] == workflow["head_commit"]["id"] == sha
            and re.fullmatch("[0-9a-f]{40}", workflow["head_commit"]["tree_id"]), "Wrong candidate workflow")
    job_name, runner, _ = JOBS[name]
    job = one(jobs, job_name)
    require(job["run_id"] == run and job["head_sha"] == sha and job["labels"] == [runner]
            and job["runner_group_id"] == 0 and job["runner_group_name"] == "GitHub Actions"
            and 0 < job["run_attempt"] <= workflow["run_attempt"]
            and job["status"] == "completed" and job["conclusion"] == "success",
            "Requires a successful job: " + job_name)
    item = one(artifacts, name)
    origin = item["workflow_run"]
    require(origin["head_sha"] == sha and origin["head_branch"] == branch and origin["id"] == run
            and origin["repository_id"] == origin["head_repository_id"] == REPO_ID,
            "Unexpected artifact origin")
    require(item["expired"] is False and re.fullmatch(r"sha256:[a-f0-9]{64}", item["digest"])
            and 0 < item["size_in_bytes"] <= LIMIT and type(item["id"]) is int and item["id"] > 0,
            "Unavailable or unverifiable artifact")
    require(datetime.fromisoformat(job["started_at"]) <= datetime.fromisoformat(item["created_at"])
            <= datetime.fromisoformat(job["completed_at"]), "Artifact outside producing job")
    return dict(schema=2, repository=REPO, repository_id=REPO_ID, workflow=WORKFLOW_ID, run=run,
                branch=branch, sha=sha, tree=workflow["head_commit"]["tree_id"], version=pins["sdk"],
                job={key: job[key] for key in ("id", "name", "run_attempt", "labels", "started_at",
                                              "completed_at", "conclusion", "runner_group_name")},
                artifact={key: item[key] for key in ("id", "name", "size_in_bytes", "digest", "created_at")})


def verify_upload(receipt, raw):
    """The run's artifact list alone does not identify which job uploaded a file."""
    item = receipt["artifact"]
    lines = [line.split(b" ", 1)[-1] for line in raw.splitlines()]
    digest_line = f"SHA256 digest of uploaded artifact is {item['digest'][7:]}".encode()
    marker = f"Artifact {item['name']} successfully finalized. Artifact ID {item['id']}".encode()
    link = f"Artifact download URL: https://github.com/{REPO}/actions/runs/{receipt['run']}/artifacts/{item['id']}".encode()
    require(lines.count(marker) == lines.count(link) == 1, "Artifact not uploaded by the selected job")
    pos = lines.index(marker)
    require(digest_line in lines[max(0, pos - 5):pos] and link in lines[pos:pos + 6],
            "Inconsistent upload log")
    return hashlib.sha256(raw).hexdigest()


def validate_catalog(data, pins):
    catalog = data / "catalog"
    index = json.loads((catalog / "catalog.json").read_bytes())
    packages = {"surfacephp/" + k: v for k, v in pins["plugins"].items()}
    packages["surfacephp/dev-client"] = pins["dev-client"]
    require(index["schema"] == 1 and index["sdk"] == pins["sdk"]
            and len(packages) == 35 and packages.keys() == index["packages"].keys(),
            "Incorrect public release catalog")
    files = {"catalog/catalog.json"}
    for name, version in packages.items():
        entry = index["packages"][name]
        archive = catalog / "packages" / (name.split("/")[1] + "-" + version + ".zip")
        require(entry["version"] == version and not entry["native"] and archive.is_file()
                and digest(archive) == entry["sha256"], "Different package: " + name)
        with zipfile.ZipFile(archive) as z:
            manifest = json.loads(z.read("composer.json"))
            require(manifest["name"] == name and manifest["version"] == version, "Wrong Composer manifest")
            names = set()
            for item in z.infolist():
                path = check_path(item.orig_filename)
                require(path not in names and stat.S_ISREG(item.external_attr >> 16), "Invalid package member")
                names.add(path)
        files.add(archive.relative_to(data).as_posix())
    require(files == {p.relative_to(data).as_posix() for p in data.rglob("*") if p.is_file()},
            "Unexpected files in catalog")


def check_path(path):
    name = path.removesuffix("/")
    key = PurePosixPath(name)
    require(name and str(key) == name and key.parts and not key.is_absolute()
            and ".." not in key.parts and not re.search(r"[\\:\x00-\x1f]", name)
            and all(part.rstrip(". ") == part and part.lower() != ".git" for part in key.parts),
            "Invalid artifact path")
    return name


def unpack(data, dest, *, tar=False):
    """Never follow links, restore owners, or use archive-provided special bits."""
    remaining = LIMIT
    seen = set()
    dest.mkdir()
    if tar and hasattr(data, "read"):
        reader = tarfile.open(fileobj=data, mode="r|", bufsize=256 * 1024)
    else:
        reader = tarfile.open(data, "r:") if tar else zipfile.ZipFile(data)
    with reader as archive:
        for info in archive if tar else archive.infolist():
            if tar:
                require(info.isfile() or info.isdir(), "Non-regular tar entry")
                raw, mode, size, directory = info.name, info.mode, info.size, info.isdir()
            else:
                raw, mode = info.orig_filename, info.external_attr >> 16
                size, directory = info.file_size, info.is_dir()
                require(stat.S_IFMT(mode) in (0, stat.S_IFDIR if directory else stat.S_IFREG),
                        "Non-regular zip entry")
            name = check_path(raw)
            require(name not in seen and len(seen) < 30000 and 0 <= size <= remaining, "Invalid artifact inventory")
            seen.add(name)
            remaining -= size
            target = dest / name
            if directory:
                require(size == 0, "Unexpected directory data")
                target.mkdir(parents=True, exist_ok=True)
                continue
            target.parent.mkdir(parents=True, exist_ok=True)
            with (archive.extractfile(info) if tar else archive.open(info)) as src, target.open("xb") as out:
                shutil.copyfileobj(src, out, 256 * 1024)
                require(out.tell() == size, "Incomplete artifact member")
            target.chmod(0o755 if mode & 0o111 else 0o644)
    require(seen, "Empty artifact")
    return seen


def extract(path, folder, receipt):
    item = receipt["artifact"]
    require(item["size_in_bytes"] == path.stat().st_size and item["digest"] == "sha256:" + digest(path),
            "GitHub artifact size or SHA-256 differs")
    tar = JOBS[item["name"]][2]
    data = folder / "data"
    if tar:
        # Stream the tarball so the SDK never needs two full uncompressed
        # copies. Reach ZIP EOF even when tar ends with padding.
        with zipfile.ZipFile(path) as archive:
            require(archive.namelist() == [tar], "Expected a single tar archive")
            info = archive.getinfo(tar)
            require(info.orig_filename == tar and stat.S_IFMT(info.external_attr >> 16) in (0, stat.S_IFREG)
                    and 0 < info.file_size <= LIMIT, "Invalid outer archive")
            with archive.open(info) as stream:
                unpack(stream, data, tar=True)
                while stream.read(256 * 1024):
                    pass
    else:
        unpack(path, data)
    receipt["files"] = {p.relative_to(data).as_posix(): digest(p) for p in sorted(data.rglob("*")) if p.is_file()}
    require(receipt["files"], "No files in artifact")
    return data


def verify(folder, name, sha, receipt_sha256, *, tree=None, run=None):
    require(not folder.is_symlink() and not (folder / "receipt.json").is_symlink(), "Linked artifact receipt")
    raw = (folder / "receipt.json").read_bytes()
    require(hashlib.sha256(raw).hexdigest() == receipt_sha256, "Different artifact receipt")
    receipt = json.loads(raw)
    job = receipt["job"]
    require(receipt["schema"] == 2 and receipt["repository"] == REPO and receipt["repository_id"] == REPO_ID
            and receipt["workflow"] == WORKFLOW_ID and receipt["sha"] == sha and receipt["artifact"]["name"] == name
            and job["name"] == JOBS[name][0] and job["conclusion"] == "success"
            and job["runner_group_name"] == "GitHub Actions" and job["labels"] == [JOBS[name][1]]
            and re.fullmatch(r"[0-9a-f]{64}", job["logSha256"]) and job["run_attempt"] > 0
            and (tree is None or receipt["tree"] == tree) and (run is None or receipt["run"] == run),
            "Wrong artifact receipt")
    root = folder / "data"
    require(root.is_dir() and not root.is_symlink(), "Missing artifact directory")
    files = {}
    for path in root.rglob("*"):
        require(not path.is_symlink() and (path.is_dir() or path.is_file()), "Unexpected artifact entry")
        if path.is_file():
            files[path.relative_to(root).as_posix()] = digest(path)
    require(files and files == receipt["files"], "Artifact changed after download")
    return receipt


def provenance(run, sha, name, pins):
    endpoint = f"runs/{run}"
    receipt = metadata(run, sha, name, get(endpoint), get(endpoint + "/jobs?per_page=100")["jobs"],
                       get(endpoint + "/artifacts?per_page=100")["artifacts"], pins)
    log = api(f"jobs/{receipt['job']['id']}/logs", stdout=sp.PIPE).stdout
    receipt["job"]["logSha256"] = verify_upload(receipt, log)
    return receipt


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("run", type=int)
    parser.add_argument("sha")
    parser.add_argument("name", choices=JOBS)
    parser.add_argument("output", type=Path)
    parser.add_argument("--scratch", type=Path, help="Temporary storage for compressed downloads")
    parser.add_argument("--source", type=Path, help="Verify a matching local Git commit and tree before downloading")
    args = parser.parse_args()
    os.umask(0o077)
    require(not args.output.is_symlink() and not args.output.exists(), "Use a fresh artifact directory")
    pins = json.loads((ROOT / "scripts/component-versions.json").read_bytes())
    receipt = provenance(args.run, args.sha, args.name, pins)
    if args.source:
        tree = sp.check_output(["git", "-C", args.source, "rev-parse", "--verify", args.sha + "^{tree}"],
                               text=True).strip()
        require(tree == receipt["tree"], "Different local Git tree")
    args.output.parent.mkdir(parents=True, exist_ok=True)
    with (tempfile.TemporaryDirectory(dir=args.output.parent) as tmp,
          tempfile.TemporaryDirectory(dir=args.scratch or args.output.parent) as scratch):
        folder = Path(tmp)
        path = Path(scratch) / "artifact.zip"
        with path.open("xb") as out:
            api(f"artifacts/{receipt['artifact']['id']}/zip", stdout=out)
        data = extract(path, folder, receipt)
        if args.name == "rc-catalog":
            validate_catalog(data, pins)
        path.unlink()
        report = folder / "receipt.json"
        report.write_text(json.dumps(receipt, indent=2) + "\n")
        checksum = digest(report)
        folder.rename(args.output)
    print(args.sha, args.name, receipt["artifact"]["digest"], len(receipt["files"]), "files")
    print("Receipt SHA-256:", checksum)


if __name__ == "__main__":
    main()
