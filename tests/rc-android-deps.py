"""Offline tests for the pinned Android dependencies and mirror failover."""
import hashlib
from pathlib import Path
import subprocess as sp
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts"))
import rc_android_deps as zxing


class Dependencies(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.out = Path(tmp.name) / "new folder"
        self.pins = {name: (hashlib.sha256(name.encode()).hexdigest(), sources)
                     for name, (_, sources) in zxing.SOURCES.items()}

    def test_rate_limit_and_partial_file(self):
        calls = []

        def transfer(url, path):
            calls.append(url)
            self.assertFalse(path.exists())
            if url == self.pins[path.name][1][0]:
                path.write_bytes(b"incomplete")
                raise sp.CalledProcessError(22, "curl", stderr="HTTP 429")
            path.write_bytes(path.name.encode())

        with patch.object(zxing, "SOURCES", self.pins), patch.object(zxing, "fetch", side_effect=transfer):
            zxing.prepare(self.out)
            self.assertEqual(calls, [url for _, sources in self.pins.values() for url in sources[:2]])
            self.assertEqual({p.name: p.read_bytes() for p in self.out.iterdir()}, {k: k.encode() for k in self.pins})
            with self.assertRaises(FileExistsError):
                zxing.prepare(self.out)

    def test_wrong_digest_fails_closed(self):
        for name in self.pins:
            def transfer(url, path):
                path.write_bytes(b"wrong" if path.name == name else path.name.encode())
            with self.subTest(name=name), patch.object(zxing, "SOURCES", self.pins), \
                    patch.object(zxing, "fetch", side_effect=transfer) as network:
                with self.assertRaisesRegex(ValueError, "SHA-256 mismatch"):
                    zxing.prepare(self.out)
                self.assertFalse(self.out.exists())
                self.assertEqual(network.call_count, 1 + list(self.pins).index(name))

    def test_exhausted(self):
        with patch.object(zxing, "fetch", side_effect=sp.TimeoutExpired("curl", 40)) as network:
            with self.assertRaisesRegex(RuntimeError, "core.jar"):
                zxing.prepare(self.out)
            self.assertEqual(network.call_count, len(self.pins["core.jar"][1]))
            self.assertFalse(self.out.exists())

    def test_android_json_is_separate(self):
        name = "android-json.jar"
        pin, urls = zxing.JSON_SOURCES[name]
        self.assertIn(pin, (ROOT / "tests/android-callbacks.py").read_text())
        self.assertTrue(all(url.startswith("https://") and url.endswith("android-json-0.0.20131108.vaadin1.jar")
                            for url in urls))
        fixture = {name: (hashlib.sha256(b"fixture").hexdigest(), urls)}
        with patch.object(zxing, "JSON_SOURCES", fixture), patch.object(
                zxing, "fetch", side_effect=lambda url, file: file.write_bytes(b"fixture")) as network:
            zxing.prepare(self.out, android_json=True)
            self.assertEqual([p.name for p in self.out.iterdir()], [name])
            self.assertEqual(network.call_count, 1)
            self.assertEqual(network.call_args.args[0], urls[0])

    def test_download_policy(self):
        self.assertIn(zxing.SOURCES["core.jar"][0], (ROOT / "scripts/build-android-sdk.sh").read_text())
        for name, (pin, sources) in zxing.SOURCES.items():
            self.assertRegex(pin, "^[0-9a-f]{64}$")
            for url in sources:
                self.assertTrue(url.startswith("https://") and "3.5.3" in url)
                with patch.object(sp, "run") as run:
                    zxing.fetch(url, self.out / name)
                    args = run.call_args.args[0]
                    self.assertEqual(args[:6], ["curl", "-q", "--proto", "=https", "--proto-redir", "=https"])
                    self.assertEqual(args[-1], url)
                    self.assertEqual("Accept: application/vnd.github.raw+json" in args, "api.github.com" in url)
                    self.assertTrue(run.call_args.kwargs["check"])


if __name__ == "__main__":
    unittest.main()
