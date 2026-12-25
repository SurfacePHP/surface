"""Fetch pinned Android build and JVM test dependencies from official sources."""
import argparse
import hashlib
from pathlib import Path
import subprocess as sp
import tempfile
from urllib.parse import urlsplit


def maven(path):
    return tuple(base + path for base in (
        "https://repo.maven.apache.org/maven2/",
        "https://maven-central.storage-download.googleapis.com/maven2/",
        "https://repo1.maven.org/maven2/",
    ))


SOURCES = {
    "core.jar": ("8d8064c1636fdaef7189dd9055c7d59950a8940a12f2293956446ec3c109fd82",
                 maven("com/google/zxing/core/3.5.3/core-3.5.3.jar")),
    "ZXing-LICENSE": ("3f62881f0566227a24b12e5a754cc79f39aaa94883038e95c94812e1f50af42f", (
        "https://raw.githubusercontent.com/zxing/zxing/zxing-3.5.3/LICENSE",
        "https://api.github.com/repos/zxing/zxing/contents/LICENSE?ref=zxing-3.5.3",
    )),
}
JSON_SOURCES = {
    "android-json.jar": ("dfb7bae2f404cfe0b72b4d23944698cb716b7665171812a0a4d0f5926c0fac79",
                         maven("com/vaadin/external/google/android-json/0.0.20131108.vaadin1/"
                               "android-json-0.0.20131108.vaadin1.jar")),
}


def fetch(url, file):
    headers = ["-H", "Accept: application/vnd.github.raw+json"] if urlsplit(url).hostname == "api.github.com" else []
    sp.run(["curl", "-q", "--proto", "=https", "--proto-redir", "=https", "--max-redirs", "3", "-fsSL",
            "--max-filesize", "1048576", "--connect-timeout", "10", "--max-time", "30", *headers,
            "--output", file, url], check=True, timeout=40)


def prepare(output, *, android_json=False):
    label, files = ("Android JSON", JSON_SOURCES) if android_json else ("ZXing", SOURCES)
    if output.exists() or output.is_symlink():
        raise FileExistsError("Choose a fresh dependency directory")
    with tempfile.TemporaryDirectory(dir=output.parent) as tmp:
        stage = Path(tmp) / "verified"
        stage.mkdir()
        for name, (pin, sources) in files.items():
            file = stage / name
            for url in sources:
                print("Fetching", label, name, "from", urlsplit(url).hostname, flush=True)
                try:
                    fetch(url, file)
                except sp.SubprocessError:
                    # A partial transfer must never be reused by the next mirror.
                    file.unlink(missing_ok=True)
                    continue
                if not file.is_file() or file.is_symlink() or hashlib.sha256(file.read_bytes()).hexdigest() != pin:
                    raise ValueError(label + " SHA-256 mismatch: " + name)
                print(label, "verified:", name, flush=True)
                break
            else:
                raise RuntimeError("No source available for " + label + " " + name)
        stage.rename(output)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("directory", type=Path)
    parser.add_argument("--android-json", action="store_true", help="Only download the JVM test dependency")
    args = parser.parse_args()
    prepare(args.directory, android_json=args.android_json)
