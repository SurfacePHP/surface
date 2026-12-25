"""Validate the self-contained public source tree before spending time on native builds."""
import json
from pathlib import Path
import re
import subprocess
import sys


def validate(branch, pins, roots):
    version = pins["sdk"]
    if not re.fullmatch(r"1\.0\.0-rc\.[1-9][0-9]?", version) or branch != "ci/rc/" + version:
        raise ValueError("Expected the branch for this exact release candidate")
    if len(pins["plugins"]) != 34 or set(pins["plugins"]) != set(roots):
        raise ValueError("Wrong public plugin list")
    return version


def main():
    root = Path(__file__).resolve().parents[1]
    pins = json.loads((root / "scripts/component-versions.json").read_bytes())
    version = validate(sys.argv[1], pins, [p.name for p in (root / "plugins").iterdir()])
    files = subprocess.check_output(["git", "ls-files", "-s", "-z"], cwd=root)
    for row in files.split(b"\0"):
        if not row:
            continue
        attrs, path = row.decode().split("\t", 1)
        if attrs.split()[0] not in ("100644", "100755") or any(
            part in (".surface", ".env", "target", "vendor", "node_modules", "SURFACE-V1-PROMPT.md")
            for part in Path(path).parts
        ):
            raise ValueError("Source tree contains a non-source file or an unresolved repository")
    for name in ("apps/surface-go/composer.lock", "tools/local-dev-client/LICENSE", "tools/plugin-skeleton/LICENSE"):
        if not (root / name).is_file():
            raise ValueError("Missing component: " + name)
    print("Source verified:", version, len(pins["plugins"]), "plugins")


if __name__ == "__main__":
    main()
