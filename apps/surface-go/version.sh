#!/usr/bin/env bash
# Sourced by both mobile builds after Composer has prepared vendor/.
version="$(php -r 'echo json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR)->go;' \
    "$root/scripts/component-versions.json")"
if [[ ! $version =~ ^(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]?)\.(0|[1-9][0-9]?)(-(beta|rc)\.([1-9][0-9]?))?$ ]]; then
    echo "Unsupported SurfacePHP release version: $version" >&2
    exit 1
fi
# Reserve 1..99 for beta, 101..199 for RC and 200 for the final release.
# The next patch starts at a higher code, including its earliest beta.
code=$(((10#${BASH_REMATCH[1]} * 10000 + 10#${BASH_REMATCH[2]} * 100 + 10#${BASH_REMATCH[3]}) * 200))
case "${BASH_REMATCH[5]:-}" in
    beta) code=$((code + 10#${BASH_REMATCH[6]})) ;;
    rc) code=$((code + 100 + 10#${BASH_REMATCH[6]})) ;;
    '') code=$((code + 200)) ;;
esac
printf '%s\n' "$version" > "$project/vendor/surface-version.txt"
