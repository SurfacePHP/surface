#!/usr/bin/env bash
set -euo pipefail
bundle="${1:?Expected an app bundle}"
out="${2:?Expected an IPA output path}"
[[ -d "$bundle" && "$out" == *.ipa && ! -e "$out" && ! -L "$out" ]] || exit 1
work="$(mktemp -d "$(dirname "$out")/.ipa.XXXXXXXX")"
trap 'rm -rf -- "$work"' EXIT
mkdir "$work/Payload"
/usr/bin/ditto "$bundle" "$work/Payload/SurfacePHP.app"
(cd "$work" && /usr/bin/ditto -c -k --keepParent --norsrc Payload app.ipa)
/usr/bin/unzip -tq "$work/app.ipa"
mv -n "$work/app.ipa" "$out"
[[ ! -e "$work/app.ipa" ]]
