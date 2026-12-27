"""Exercise offline candidate delivery checks without modifying release files."""
import io
import json
from pathlib import Path
import stat
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch
import zipfile


ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts"))
import rc_delivery as delivery


class Delivery(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.tmp = Path(folder.name)

    def archive(self, *entries):
        stream = io.BytesIO()
        with zipfile.ZipFile(stream, "w") as archive:
            for name in entries:
                archive.writestr(name, b"test data")
        return stream

    def test_inventory(self):
        with zipfile.ZipFile(self.archive("surface", "studio/start.php")) as archive:
            hashes, size = delivery.archive_files(archive)
        self.assertEqual(size, 18)
        self.assertEqual(hashes, dict.fromkeys(["surface", "studio/start.php"], delivery.sha(b"test data")))
        (self.tmp / "surface").write_bytes(b"test data")
        self.assertEqual(delivery.files(self.tmp), {"surface": hashes["surface"]})

    def test_ios_builder_requires_exact_ipa_archiver(self):
        source = ROOT / "platform/apple/archive-ipa.sh"
        for entries in ([], [source.read_bytes()], [b"changed"], [source.read_bytes()] * 2):
            stream = io.BytesIO()
            with tarfile.open(fileobj=stream, mode="w:gz") as out:
                for data in entries:
                    info = tarfile.TarInfo("platform/apple/archive-ipa.sh")
                    info.size, info.mode = len(data), 0o755
                    out.addfile(info, io.BytesIO(data))
            stream.seek(0)
            with patch.object(delivery.runpy, "run_path", return_value={"sources": lambda: [source]}):
                if entries == [source.read_bytes()]:
                    delivery.ios_builder(stream)
                else:
                    self.assertRaises(ValueError, delivery.ios_builder, stream)

    def test_unsafe_paths(self):
        for name in ("/absolute", "../escape", "surface/app.php", "SURFace", ".env", ".env.local",
                     "studio/.git/config", "studio/AUTH.json", "studio/keys/dev.JKS", "project/debug.apk",
                     "app/google-services.json", "app/GoogleService-Info.plist", "unexpected/a.ipa",
                     "lib/libsurface_plugin_x.so", "windows/surface_plugin_x.dll", "plugins/stale", "a/./b"):
            with self.subTest(name=name), zipfile.ZipFile(self.archive("surface", name)) as z:
                with self.assertRaises(ValueError):
                    delivery.archive_files(z)

    def test_link_and_special_files(self):
        for mode in (stat.S_IFLNK, stat.S_IFIFO, stat.S_IFREG | stat.S_ISUID):
            entry = zipfile.ZipInfo("sdk")
            entry.external_attr = (mode | 0o777) << 16
            with self.subTest(mode=mode), zipfile.ZipFile(self.archive(entry)) as z:
                with self.assertRaises(ValueError):
                    delivery.archive_files(z)
        (self.tmp / "real").write_bytes(b"data")
        (self.tmp / "alias").symlink_to(self.tmp / "real")
        with self.assertRaises(ValueError):
            delivery.files(self.tmp)

    def test_crc(self):
        raw = self.archive("surface").getvalue().replace(b"test data", b"TEST data")
        with zipfile.ZipFile(io.BytesIO(raw)) as z, self.assertRaises(zipfile.BadZipFile):
            delivery.archive_files(z)

    def test_template(self):
        url = delivery.STUDIO_URL
        base = b"base=" + url + b"0.6.0\nsigned\n"
        body = base.replace(b"0.6.0", b"1.0.0-rc.2")
        with patch.object(delivery, "STUDIO_TEMPLATE", delivery.sha(base)):
            delivery.template(body, "1.0.0-rc.2")
            for bad in (base, body.replace(b"signed", b"unchecked"), body + body, body.replace(b"rc.2", b"rc.21")):
                with self.subTest(body=bad), self.assertRaises(ValueError):
                    delivery.template(bad, "1.0.0-rc.2")

    def test_companions(self):
        for target, path in (("linux-x64", "linux/libsurface_plugin_{}.so"),
                             ("windows-x64", "windows/x64/surface_plugin_{}.dll"),
                             ("macos-arm64", "macos/arm64/libsurface_plugin_{}.dylib")):
            keys = [path.format(i) for i in range(22)]
            if target == "linux-x64":
                keys.extend("android/" + abi + "/libsurface_plugin_device.so" for abi in ["arm64-v8a", "x86_64"])
            assets = {key: delivery.sha(key.encode()) for key in keys}
            files = {name.replace("/", "-"): value for name, value in assets.items()}
            self.assertEqual(delivery.companions(target, assets, files), files.keys())
            for bad in ({}, dict(list(assets.items())[:-1]), assets | {"other/extra.so": "b" * 64},
                        assets | {keys[0]: "f" * 64}):
                with self.subTest(target=target, size=len(bad)), self.assertRaises(ValueError):
                    delivery.companions(target, bad, files)

    def test_installed_report(self):
        path = self.tmp / "verified.json"
        record = dict(input={"sdk": "d" * 64}, profiles="a" * 64, cli={"cli": "f" * 64})
        with patch.object(delivery.rc_installed, "check", return_value=record) as check:
            path.write_text(json.dumps(record, indent=2, sort_keys=True) + "\n")
            observed = delivery.installed("desktop", "1" * 40, self.tmp, self.tmp)
            check.assert_called_once_with("desktop", "1" * 40, self.tmp, self.tmp)
            self.assertEqual(observed, dict(result=record, verified=delivery.digest(path)))
            path.write_text(path.read_text().replace("a" * 64, "b" * 64))
            with self.assertRaises(ValueError):
                delivery.installed("desktop", "1" * 40, self.tmp, self.tmp)

    def test_unsupported_target(self):
        with self.assertRaises(ValueError):
            delivery.source_map("windows-arm64")
        with self.assertRaises(ValueError):
            delivery.release(self.tmp, "macos-x64", self.tmp)


if __name__ == "__main__":
    unittest.main()
