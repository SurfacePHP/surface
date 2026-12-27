"""Exercise the public workflow gate with offline job responses."""
import json
from pathlib import Path
import sys
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts"))
import rc_checks as checks


class RequiredJobs(unittest.TestCase):
    def setUp(self):
        self.sha = "a" * 40
        repo = dict(id=checks.REPO_ID, full_name=checks.REPO, private=False)
        version = json.loads((ROOT / "scripts/component-versions.json").read_bytes())["sdk"]
        self.source = dict(sha=self.sha, tree="b" * 40, branch="ci/rc/" + version, version=version)
        self.run = dict(id=42, repository=repo, head_repository=repo, status="completed", conclusion="success",
                        path=".github/workflows/rc.yml", workflow_id=checks.WORKFLOW_ID, event="push",
                        head_sha=self.sha, head_branch=self.source["branch"], run_attempt=2,
                        head_commit=dict(id=self.sha, tree_id=self.source["tree"]))
        self.jobs = [self.job(i, name, checks.RUNNERS[name], steps)
                     for i, (name, steps) in enumerate(checks.CHECKS.items(), 1)]
        self.jobs.extend(self.job(i, name, None, ()) for i, name in enumerate(sorted(checks.OPTIONAL), 100))

    def job(self, index, name, runner, steps):
        return dict(name=name, id=index, run_id=42, head_sha=self.sha, status="completed", run_attempt=1,
                    conclusion="success" if runner else "skipped", labels=[runner] if runner else [],
                    runner_group_id=0, runner_group_name="GitHub Actions", started_at="2026-01-01T00:00:00Z",
                    completed_at="2026-01-01T00:01:00Z",
                    steps=[dict(name=step, status="completed", conclusion="success") for step in steps])

    def test_complete(self):
        result = checks.verify_run(self.source, 42, self.run, self.jobs)
        self.assertEqual(set(result["jobs"]), set(checks.CHECKS))
        self.assertIn("sdk / installed (desktop)", result["jobs"])
        self.assertIn("sdk / installed (android)", result["jobs"])
        self.assertIn("sdk / runtime", result["jobs"])
        self.assertIn("apple / ios", result["jobs"])
        self.assertEqual(result["jobs"]["sdk / windows"]["runner"], "windows-2022")

    def test_installer_steps_are_mandatory(self):
        for name in ("Test per-user setup, recovery, shortcuts and uninstall",
                     "Verify SDK rollback with persistent and transient Windows locks",
                     "Package, install and remove a Windows application",
                     "Verify Authenticode with an ephemeral certificate"):
            windows = next(job for job in self.jobs if job["name"] == "sdk / windows")
            remaining = [s for s in windows["steps"] if s["name"] != name]
            with self.subTest(name=name), patch.dict(windows, steps=remaining), self.assertRaises(ValueError):
                checks.verify_run(self.source, 42, self.run, self.jobs)

    def test_run_identity(self):
        for change in [dict(conclusion="failure"), dict(status="in_progress"), dict(event="workflow_dispatch"),
                       dict(head_branch="main"), dict(workflow_id=checks.PHP_ID), dict(head_sha="e"*40),
                       dict(head_commit=dict(id=self.sha, tree_id="0"*40)),
                       dict(repository=self.run["repository"] | {"private": True}),
                       dict(head_repository=self.run["repository"] | {"id": 0})]:
            with self.subTest(change=change), self.assertRaises(ValueError):
                checks.verify_run(self.source, 42, self.run | change, self.jobs)

    def test_required_job(self):
        for index, job in enumerate(self.jobs):
            if job["name"] in checks.OPTIONAL:
                continue
            other = self.jobs[:index] + self.jobs[index + 1:]
            for change in [None, dict(status="queued"), dict(conclusion="skipped"), dict(labels=["self-hosted"]),
                           dict(runner_group_id=1), dict(run_attempt=3), dict(run_id=1), dict(head_sha="d"*40),
                           dict(id=other[0]["id"]), dict(name=other[0]["name"])]:
                with self.subTest(job=job["name"], change=change), self.assertRaises(ValueError):
                    checks.verify_run(self.source, 42, self.run, other + ([job | change] if change else []))

    def test_steps(self):
        for job in self.jobs:
            for step in job["steps"]:
                for status in ("failure", "skipped"):
                    with self.subTest(step=step["name"], status=status), self.assertRaises(ValueError):
                        with patch.dict(step, conclusion=status):
                            checks.verify_run(self.source, 42, self.run, self.jobs)
        with self.assertRaises(ValueError):
            checks.verify_run(self.source, 42, self.run, self.jobs + [self.job(200, "other", "custom", ())])
        self.jobs[0]["steps"].append(self.jobs[0]["steps"][0])
        with self.assertRaises(ValueError):
            checks.verify_run(self.source, 42, self.run, self.jobs)

    def test_pagination(self):
        with patch.object(checks, "get", side_effect=[self.run, dict(jobs=self.jobs, total_count=len(self.jobs)+1)]):
            with self.assertRaisesRegex(ValueError, "Incomplete job inventory"):
                checks.fetch(self.source, 42)

    def test_php_matrix(self):
        run = self.run | dict(path=".github/workflows/php-tests.yml", workflow_id=checks.PHP_ID)
        jobs = [self.job(i, name, *rule) for i, (name, rule) in enumerate(checks.PHP_JOBS.items(), 1)]
        proof = checks.verify_run(self.source, 42, run, jobs, php=True)
        self.assertEqual(set(proof["jobs"]), {"phpunit (8.4)", "phpunit (8.5)", "phpunit (8.6)"})
        for missing in range(3):
            with self.assertRaises(ValueError):
                checks.verify_run(self.source, 42, run, jobs[:missing] + jobs[missing+1:], php=True)
        with self.assertRaises(ValueError):
            checks.verify_run(self.source, 42, run, jobs)


if __name__ == "__main__":
    unittest.main()
