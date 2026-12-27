"""Exercise deterministic candidate packaging without accessing GitHub or a real SDK."""
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch
import zipfile


ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts"))
import rc_kit as kit


class CandidateKit(unittest.TestCase):
    def setUp(self):
        scratch = tempfile.TemporaryDirectory()
        self.addCleanup(scratch.cleanup)
        self.tmp = Path(scratch.name)
        self.version = json.loads((ROOT / "scripts/component-versions.json").read_bytes())["sdk"]
        self.base = kit.identity(self.version, "linux-x64")
        file = self.tmp / "launcher"
        file.write_bytes(b"#!/bin/sh\nexit 0\n")
        self.entries = {"catalog/catalog.json": b"{}", "start-studio.sh": file, "README.md": b"test"}

    def test_reproducible(self):
        first = kit.archive(self.tmp / "first", self.base, self.entries)
        self.entries["start-studio.sh"].chmod(0o711)
        second = kit.archive(self.tmp / "second", self.base, dict(reversed(self.entries.items())))
        self.assertEqual(first, second)
        self.assertEqual(first["files"], 4)
        with zipfile.ZipFile(self.tmp / "first" / first["name"]) as z:
            pin = z.read(self.base + "/SHA256SUMS")
            self.assertEqual(kit.sums(kit.hashes(self.entries)), pin)
            self.assertEqual(first["checksums"], kit.sha(pin))
            self.assertEqual(z.getinfo(self.base + "/start-studio.sh").external_attr >> 16, 0o100755)
            self.assertEqual(z.getinfo(self.base + "/README.md").external_attr >> 16, 0o100644)
        with self.assertRaises(ValueError):
            kit.archive(self.tmp / "first", self.base, self.entries)

    def test_stable_and_unknown(self):
        for version in ("1.0.0", "1.0.0-rc.02", "1.0.0-rc.100", "1.0.0-rc.2\n", "v1.0.0-rc.2", "main"):
            with self.subTest(version=version), self.assertRaises(ValueError):
                kit.identity(version, "linux-x64")
            with self.assertRaises(ValueError):
                kit.archive(self.tmp, f"SurfacePHP-{version}-linux-x64", self.entries)
        with self.assertRaises(ValueError):
            kit.identity(self.version, "macos-x64")

    def test_forbidden_and_ambiguous_names(self):
        for key in ("../file", "/root", "a/./b", "a\\b", "SDK/.env", "extra.log", "client.apk", "release.keystore",
                    "foo/ID_rsa", "a/NUL.txt", "NUL", "x/LPT1", "name*", "a:stream", "README.MD", "rEaDme.md/test",
                    ".surface/plugin", "SHA256SUMS", "sha256SUMS", "SHa256sums/foo", "secret.pem", "logs/ß",
                    "C:/absolute"):
            with self.subTest(key=key), self.assertRaises(ValueError):
                kit.archive(self.tmp, self.base, self.entries | {key: b"wrong"})
        alias = self.tmp / "alias"
        alias.symlink_to(self.entries["start-studio.sh"])
        with self.assertRaises(ValueError):
            kit.archive(self.tmp, self.base, self.entries | {"alias": alias})

    def test_no_public_file_after_input_change(self):
        expected = kit.hashes(self.entries)
        target = self.tmp / (self.base + ".zip")
        with self.assertRaisesRegex(ValueError, "changed after verification"):
            kit.archive(self.tmp, self.base, self.entries | {"README.md": b"altered"}, prepared=expected)
        self.assertFalse(target.exists())
        path = self.entries["start-studio.sh"]
        orig = kit.hashes

        def change_after_hash(entries):
            result = orig(entries)
            path.write_bytes(b"#!/bin/sh\nexit 1\n")
            return result

        with patch.object(kit, "hashes", side_effect=change_after_hash), self.assertRaisesRegex(ValueError, "Changed kit"):
            kit.archive(self.tmp, self.base, self.entries, prepared=expected)
        self.assertFalse(target.exists())
        self.assertEqual(list(self.tmp.iterdir()), [path])

    def test_substitution(self):
        meta = kit.archive(self.tmp, self.base, self.entries)
        file = self.tmp / meta["name"]
        expected = kit.hashes(self.entries)
        with self.assertRaises(ValueError):
            kit.verify_archive(file, self.base, expected | {"README.md": "c" * 64})
        with zipfile.ZipFile(file, "a") as z:
            z.writestr(self.base + "/unexpected", b"extra")
        with self.assertRaises(ValueError):
            kit.verify_archive(file, self.base, expected)

    def test_expected_inputs(self):
        for name in kit.TARGETS:
            docs = kit.documents(name)
            self.assertIn("START-HERE.md", docs)
            self.assertTrue(all((ROOT / file).is_file() for file in docs.values()))
            self.assertTrue(all(kit.member_name(key) == key for key in docs))
            self.assertEqual("verify.sh" in docs, name == "linux-x64")
            self.assertEqual("checks/windows-kit.ps1" in docs, name == "windows-x64")
            self.assertEqual("checks/ios-probes.py" in docs, name == "macos-arm64")

    def test_offline_migration_and_shortcut_example(self):
        for name in kit.TARGETS:
            docs = kit.documents(name)
            start = (ROOT / docs["START-HERE.md"]).read_text()
            for key in ("docs/release-1.0.0.md", "docs/migration-1.0.md", "docs/compatibility.md"):
                self.assertIn(f"({key})", start)
                self.assertEqual(docs[key], key)
                self.assertIn("wiki/Native-API.md#moving-from-nsh-0101-to-0111", (ROOT / key).read_text())
            native = (ROOT / docs["docs/wiki/Native-API.md"]).read_text()
            self.assertIn("### Moving from NSH 0.10.1 to 0.11.1", native)
            example = "examples/nsh-shortcut.php"
            self.assertIn(example, native)
            self.assertIn(example, start)
            self.assertIn("ShortcutInput", (ROOT / docs[example]).read_text())

    def test_receipt_scope(self):
        source = dict(sha="1" * 40, tree="2" * 40, version=self.version, branch="ci/rc/" + self.version)
        entry = dict(source, job={}, artifact={})
        pin = "a" * 64
        args = self.tmp, source, 123
        with patch.object(kit, "verify", return_value=entry) as validate:
            roots, _ = kit.receipts(*args, {"rc-catalog": pin}, ["rc-catalog"])
            validate.assert_called_once_with(self.tmp / "rc-catalog", "rc-catalog", source["sha"], pin,
                                             tree=source["tree"], run=123)
            self.assertEqual(roots, {"rc-catalog": self.tmp / "rc-catalog/data"})
            for pins in ({}, {"rc-catalog": pin, "unknown": pin}, {"rc-catalog": "no"}):
                with self.assertRaises(ValueError):
                    kit.receipts(*args, pins, ["rc-catalog"])
            validate.return_value = entry | {"branch": "main"}
            with self.assertRaises(ValueError):
                kit.receipts(*args, {"rc-catalog": pin}, ["rc-catalog"])


if __name__ == "__main__":
    unittest.main()
