#!/usr/bin/env bash
# Use each distribution's native comparator and inspect real package metadata.
set -euo pipefail
root="$(cd "$(dirname -- "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
bundle="$work/Demo Bundle"
mkdir -p "$bundle"/{app,lib,sdk}
install -m755 /usr/bin/true "$bundle/surface"
version=1.0.0-rc.1
for kind in "$@"; do
    file="$work/demo.$kind"
    if [[ $kind == pacman ]]; then
        bash "$root/platform/linux/pacman/package.sh" "$bundle" "$file" dev.surfacephp.demo "$version" Demo
        bsdtar -xOf "$file" .PKGINFO | grep -Fx 'pkgver = 1.0.0rc1-1'
        [[ "$(vercmp 1.0.0beta99 1.0.0rc1)" == -1 && "$(vercmp 1.0.0rc1 1.0.0)" == -1 ]]
    else
        bash "$root/platform/linux/deb-rpm/package.sh" "$kind" "$bundle" "$file" dev.surfacephp.demo "$version" Demo
        if [[ $kind == deb ]]; then
            [[ "$(dpkg-deb -f "$file" Version)" == '1.0.0~rc.1' ]]
            dpkg --compare-versions 1.0.0~beta.99 lt 1.0.0~rc.1
            dpkg --compare-versions 1.0.0~rc.1 lt 1.0.0
        else
            [[ "$(rpm --query --package --queryformat '%{VERSION}' "$file")" == '1.0.0~rc.1' ]]
            [[ "$(rpm --eval '%{lua:print(rpm.vercmp("1.0.0~rc.1", "1.0.0"))}')" == -1 ]]
        fi
    fi
    echo "$kind: pre-release version passed"
done
[[ $# -gt 0 ]] || { echo 'Specify one or more of pacman, deb and rpm' >&2; exit 2; }
