"""Exercise the pinned worker after an actual Git checkout with Windows line endings."""
import argparse
import os
from pathlib import Path
import shutil
import subprocess as sp
import sys
import tempfile


ROOT = Path(__file__).resolve().parents[1]
FILE = "scripts/studio-catalog.php"


def check(studio):
    source = sys.stdin.buffer.read() if studio == Path("-") else (studio / "src/Release.php").read_bytes()
    with tempfile.TemporaryDirectory() as folder:
        work = Path(folder)
        env = dict(os.environ, GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL=os.devnull)

        def git(*args):
            return sp.check_output(["git", "-c", "core.autocrlf=true", *args], env=env, cwd=work)

        git("init", "-q")
        (work / "scripts").mkdir()
        if (ROOT / ".gitattributes").exists():
            shutil.copyfile(ROOT / ".gitattributes", work / ".gitattributes")
        shutil.copyfile(ROOT / FILE, work / FILE)
        (work / "sample.txt").write_bytes(b"first\nsecond\n")
        git("add", "--", ".")
        (work / FILE).unlink()
        (work / "sample.txt").unlink()
        git("checkout-index", "--", FILE, "sample.txt")
        if (work / "sample.txt").read_bytes() != b"first\r\nsecond\r\n":
            raise RuntimeError("Git did not perform a Windows checkout")
        script = """
            require 'scripts/studio-catalog.php';
            $base = file_get_contents('php://stdin');
            if (hash('sha256', $base) !== STUDIO_BASE_WORKER) exit(2);
            $output = studioCatalogWorker($base);
            if (hash('sha256', $output) !== STUDIO_CATALOG_WORKER ||
                studioCatalogWorker(str_replace("\\n", "\\r\\n", $base)) !== $output ||
                studioCatalogWorker($output) !== $output) exit(3);
            echo STUDIO_CATALOG_WORKER, PHP_EOL;
        """
        sp.run(["php", "-r", script], cwd=work, input=source, check=True)
        print("Verified Studio transformation with core.autocrlf=true and both source line endings")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("studio", type=Path)
    check(parser.parse_args().studio)
