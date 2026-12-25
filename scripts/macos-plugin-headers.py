#!/usr/bin/env python3
"""Keep independently installed plugin sources in sync with their Apple helpers."""
import argparse
import hashlib
from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[1]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--plugins", action="append", type=Path, help="Package root, defaults to plugins")
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--ios", action="store_true", help="Check iOS UI helpers instead of macOS requests")
    mode.add_argument("--shared", action="store_true", help="Check helpers shared by both Apple platforms")
    parser.add_argument("--write", action="store_true", help="Copy the shared implementation into package trees")
    parser.add_argument("--replace", action="append", default=[], help="SHA-256 of an existing helper to update")
    args = parser.parse_args()
    if args.shared:
        templates = {name: (ROOT / "platform/apple/plugins" / name).read_bytes()
                     for name in ("apple-operation.h", "apple-authorization.h")}
        implementation = "*/native/*/*.m"
    elif args.ios:
        templates = {name: (ROOT / "platform/apple/plugins" / name).read_bytes()
                     for name in ("presentation.h", "handoff.h")}
        implementation = "*/native/apple-mobile/Plugin.m"
    else:
        templates = {"requests.h": (ROOT / "platform/macos/plugin-requests.h").read_bytes()}
        implementation = "*/native/macos/plugin.m"
    selected = {name: [] for name in templates}
    stale = {}
    for tree in args.plugins or [ROOT / "plugins"]:
        for source in sorted(tree.glob(implementation)):
            contents = source.read_text()
            for header, template in templates.items():
                include = "../" + header if args.shared else header
                if f'#include "{include}"' not in contents:
                    continue
                target = (source.parents[1] if args.shared else source.parent) / header
                if target.is_symlink() or source.resolve() != source.absolute():
                    raise ValueError("Unexpected linked source: " + str(source))
                if source.parents[2].name not in selected[header]:
                    selected[header].append(source.parents[2].name)
                current = target.read_bytes() if target.exists() else None
                if current != template:
                    if args.write and current is not None and hashlib.sha256(current).hexdigest() not in args.replace:
                        raise ValueError("Refusing to overwrite a locally edited helper: " + str(target))
                    stale[target] = template
    if not any(selected.values()):
        parser.error("No Apple helpers selected")
    for file, template in stale.items():
        print("Updating" if args.write else "Out of date:", file)
        if args.write:
            file.write_bytes(template)
    for name, packages in selected.items():
        if packages:
            print(hashlib.sha256(templates[name]).hexdigest(), name, len(packages), "packages:", ", ".join(packages))
    return int(bool(stale) and not args.write)


if __name__ == "__main__":
    sys.exit(main())
