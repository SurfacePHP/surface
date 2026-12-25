"""Test source and artifact gates using synthetic GitHub responses and tiny local archives."""
import io
import json
from pathlib import Path
import runpy
import sys
import tarfile
import tempfile
import unittest
import zipfile

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts"))
import rc_artifacts as rc

validate = runpy.run_path(str(ROOT / "scripts/rc-source.py"))["validate"]


class CandidateTests(unittest.TestCase):
    def setUp(self):
        self.pins = json.loads((ROOT / "scripts/component-versions.json").read_bytes())
        self.sha = "a" * 40
        self.branch = "ci/rc/" + self.pins["sdk"]
        repo = dict(id=rc.REPO_ID, full_name=rc.REPO, private=False)
        self.workflow = dict(id=15, repository=repo, head_repository=repo.copy(), event="push", run_attempt=1,
                             workflow_id=rc.WORKFLOW_ID, head_commit=dict(id=self.sha, tree_id="b"*40),
                             head_branch=self.branch, head_sha=self.sha, path=".github/workflows/rc.yml")
        self.job = dict(run_id=15, id=20, name="source", labels=["ubuntu-24.04"], status="completed",
                        runner_group_id=0, runner_group_name="GitHub Actions", conclusion="success",
                        head_sha=self.sha, run_attempt=1, started_at="2026-01-01T12:00:00Z", completed_at="2026-01-01T12:01:00Z")
        origin = dict(head_branch=self.branch, head_sha=self.sha, repository_id=rc.REPO_ID,
                      head_repository_id=rc.REPO_ID, id=15)
        self.item = dict(id=30, name="rc-catalog", size_in_bytes=100, digest="sha256:" + "f" * 64,
                         expired=False, created_at="2026-01-01T12:00:10Z", workflow_run=origin)
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.dir = Path(tmp.name)

    def receipt(self, **overrides):
        args = dict(run=15, sha=self.sha, name="rc-catalog", workflow=self.workflow, jobs=[self.job],
                    artifacts=[self.item], pins=self.pins)
        return rc.metadata(**(args | overrides))

    def test_versions(self):
        self.assertEqual(self.receipt()["version"], self.pins["sdk"])
        for version in ("1.0.0", "1.0.1", "1.0.0-beta.2", "1.0.0-rc.0", "1.0.0-rc.01",
                        "1.0.0-rc.1\n", "1.0.0-rc.100", "1.0.0-rc.2+build", "1.0.0-rc.١"):
            with self.subTest(version=version), self.assertRaises(ValueError):
                validate("ci/rc/" + version, self.pins | {"sdk": version}, self.pins["plugins"])
        for ref in ("main", "refs/tags/v1.0.0", self.branch + "3", self.branch + "/foo"):
            with self.assertRaises(ValueError):
                validate(ref, self.pins, self.pins["plugins"])
        with self.assertRaises(ValueError):
            validate(self.branch, self.pins, list(self.pins["plugins"])[1:])

    def test_run(self):
        for override in (dict(event="pull_request"), dict(id=16), dict(head_branch="main"),
                         dict(head_sha="b" * 40), dict(path=".github/workflows/php-tests.yml"), dict(workflow_id=0),
                         dict(head_commit=dict(id=self.sha, tree_id="unknown")),
                         dict(head_repository=self.workflow["head_repository"] | {"private": True}),
                         dict(repository=self.workflow["repository"] | {"full_name": "some/fork"})):
            with self.subTest(change=override), self.assertRaises(ValueError):
                self.receipt(workflow=self.workflow | override)

    def test_job(self):
        for override in (dict(conclusion="failure"), dict(status="in_progress"), dict(labels=["self-hosted"]),
                         dict(run_attempt=2), dict(runner_group_name="custom"), dict(runner_group_id=55),
                         dict(head_sha="b" * 40), dict(run_id=99), dict(name="other")):
            with self.subTest(change=override), self.assertRaises(ValueError):
                self.receipt(jobs=[self.job | override])
        with self.assertRaises(ValueError):
            self.receipt(jobs=[self.job, self.job])

    def test_artifact(self):
        for override in (dict(expired=True), dict(size_in_bytes=0), dict(size_in_bytes=rc.LIMIT+1),
                         dict(digest="n/a"), dict(name="other"), dict(created_at="2026-01-01T12:01:01Z"),
                         dict(workflow_run=self.item["workflow_run"] | {"head_repository_id": 0})):
            with self.subTest(change=override), self.assertRaises(ValueError):
                self.receipt(artifacts=[self.item | override])

    def test_upload_log(self):
        log = (f"T SHA256 digest of uploaded artifact is {'f'*64}\n"
               "T Finalizing artifact upload\n"
               "T Artifact rc-catalog successfully finalized. Artifact ID 30\n"
               f"T Artifact download URL: https://github.com/{rc.REPO}/actions/runs/15/artifacts/30\n").encode()
        self.assertEqual(len(rc.verify_upload(self.receipt(), log)), 64)
        for invalid in (b"", log * 2, log.replace(b"30", b"31"), log.replace(b"15", b"16"),
                        log.replace(b"ff", b"ee"), log.replace(b"rc-catalog", b"other")):
            with self.assertRaises(ValueError):
                rc.verify_upload(self.receipt(), invalid)

    def test_catalog(self):
        data = self.dir
        folder = data / "catalog/packages"
        folder.mkdir(parents=True)
        packages = {}
        for key, version in (self.pins["plugins"] | {"dev-client": self.pins["dev-client"]}).items():
            name = "surfacephp/" + key
            archive = folder / f"{key}-{version}.zip"
            with zipfile.ZipFile(archive, "w") as z:
                info = zipfile.ZipInfo("composer.json")
                info.external_attr = 0o100644 << 16
                z.writestr(info, json.dumps(dict(name=name, version=version)))
            packages[name] = dict(sha256=rc.digest(archive), version=version, native={})
        manifest = data / "catalog/catalog.json"
        def save():
            manifest.write_text(json.dumps(dict(schema=1, sdk=self.pins["sdk"], packages=packages)))
        save()
        rc.validate_catalog(data, self.pins)
        extra = folder / "extra.zip"
        extra.touch()
        with self.assertRaises(ValueError):
            rc.validate_catalog(data, self.pins)
        extra.unlink()
        archive.write_bytes(b"changed")
        with self.assertRaises(ValueError):
            rc.validate_catalog(data, self.pins)
        packages.pop(name)
        save()
        with self.assertRaises(ValueError):
            rc.validate_catalog(data, self.pins)

    def test_paths(self):
        for path in (".", "../file", "/x", "x//y", "x/./y", ".git/info", "d\\test", "a:b", "foo\x00"):
            with self.assertRaises(ValueError):
                rc.check_path(path)
        bad = self.dir / "bad.tar"
        with tarfile.open(bad, "w") as archive:
            link = tarfile.TarInfo("link")
            link.type, link.linkname = tarfile.SYMTYPE, ".."
            archive.addfile(link)
        with self.assertRaises(ValueError):
            rc.unpack(bad, self.dir / "tar", tar=True)
        with zipfile.ZipFile(self.dir / "bad.zip", "w") as archive:
            link = zipfile.ZipInfo("link")
            link.external_attr = 0o120777 << 16
            archive.writestr(link, "..")
        with self.assertRaises(ValueError):
            rc.unpack(self.dir / "bad.zip", self.dir / "zip")

    def test_download_integrity(self):
        raw = io.BytesIO()
        with tarfile.open(fileobj=raw, mode="w") as archive:
            item = tarfile.TarInfo("catalog/example")
            item.size, item.mode = 2, 0o4755
            archive.addfile(item, io.BytesIO(b"ok"))
        path = self.dir / "fixture.zip"
        with zipfile.ZipFile(path, "w") as archive:
            archive.writestr("catalog.tar", raw.getvalue())
        self.item.update(size_in_bytes=path.stat().st_size)
        with self.assertRaises(ValueError):
            rc.extract(path, self.dir, self.receipt())
        self.item.update(digest="sha256:" + rc.digest(path))
        receipt = self.receipt()
        receipt["job"]["logSha256"] = "d" * 64
        data = rc.extract(path, self.dir, receipt)
        report = self.dir / "receipt.json"
        report.write_text(json.dumps(receipt))
        args = (self.dir, "rc-catalog", self.sha, rc.digest(report))
        self.assertEqual(rc.verify(*args, tree="b"*40, run=15), receipt)
        for change in (dict(run=16), dict(tree="c"*40)):
            with self.assertRaises(ValueError):
                rc.verify(*args, **change)
        report.write_text(json.dumps(receipt | {"run": 16}))
        with self.assertRaisesRegex(ValueError, "Different artifact receipt"):
            rc.verify(*args)
        report.write_text(json.dumps(receipt))
        file = data / item.name
        self.assertEqual(file.read_bytes(), b"ok")
        self.assertEqual(file.stat().st_mode & 0o7777, 0o755)
        file.write_bytes(b"no")
        with self.assertRaises(ValueError):
            rc.verify(*args)


if __name__ == "__main__":
    unittest.main()
