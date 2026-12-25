#!/usr/bin/env bash
set -euo pipefail
unset SURFACE_DEV_CLIENT
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
php="$root/Surface.app/Contents/MacOS/php"
if [[ "${1:-}" == check || "${1:-}" == build ]]; then
    command="$1"
    shift
    platform=macos
    release=0
    dev_client=0
    platform_set=0
    paths=()
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --dev)
                [[ "$command" == build && "$dev_client" == 0 ]] || { echo "Expected build --dev" >&2; exit 2; }
                dev_client=1 ;;
            --release)
                [[ "$command" == build && "$release" == 0 ]] || { echo "Expected build --release" >&2; exit 2; }
                release=1 ;;
            --platform) platform="${2:?Specify a platform}"; platform_set=1; shift ;;
            --platform=*) platform="${1#*=}"; platform_set=1 ;;
            --*) echo "Unknown option: $1" >&2; exit 2 ;;
            *) paths+=("$1") ;;
        esac
        shift
    done
    if [[ "$dev_client" == 1 ]]; then
        if [[ "$platform_set" == 0 ]]; then platform=ios; fi
        [[ "$platform" == ios && "$release" == 0 ]] || { echo "--dev requires a non-release iOS build" >&2; exit 2; }
        export SURFACE_DEV_CLIENT=1
    fi
    if [[ "$release" == 1 ]]; then
        export SURFACE_APPLE_RELEASE=1
        : "${SURFACE_APP_VERSION:?Set SURFACE_APP_VERSION}"
        : "${SURFACE_APP_BUILD:?Set SURFACE_APP_BUILD}"
        [[ "$SURFACE_APP_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && "$SURFACE_APP_BUILD" =~ ^[1-9][0-9]*$ ]] ||
            { echo 'Expected version X.Y.Z and positive build number' >&2; exit 2; }
    else
        unset SURFACE_APPLE_RELEASE
    fi
    if [[ "$platform" != macos ]]; then
        [[ ${#paths[@]} -le 1 ]] || { echo "Usage: surface $command [project] --platform $platform" >&2; exit 2; }
        case "$command:$platform" in
            check:android|check:ios) exec "$php" "$root/mobile.php" "$platform" "${paths[0]:-.}" ;;
            build:ios) exec bash "$root/build-ios.sh" "${paths[0]:-.}" ;;
            *) echo "Unsupported platform: $platform" >&2; exit 2 ;;
        esac
    fi
    set -- "$command" ${paths[@]+"${paths[@]}"}
fi
case "${1:-help}" in
    run|check)
        command="$1"
        shift
        reload=1
        positional=()
        for argument in "$@"; do
            case "$argument" in
                --no-reload|--no-hmr) [[ "$command" == run ]] || exit 2; reload=0 ;;
                --*) echo "Unknown option: $argument" >&2; exit 2 ;;
                *) positional+=("$argument") ;;
            esac
        done
        [[ ${#positional[@]} -le 1 ]] || exit 2
        project="$(cd "${positional[0]:-.}" && pwd -P)"
        if [[ -z "${SURFACE_APP_ID:-}" ]]; then
            digest="$(printf '%s' "$project" | shasum -a 256)"
            export SURFACE_APP_ID="dev.surfacephp.${digest:0:32}"
        fi
        plugins="$(mktemp -d)"
        trap 'rm -rf "$plugins"' EXIT
        "$php" "$root/plugins.php" stage "$project" "macos/$(uname -m)" "$plugins" "$root/plugins"
        export SURFACE_PLUGIN_DIR="$plugins"
        if [[ "$command" == check ]]; then
            "$root/Surface.app/Contents/MacOS/surface" --check "$project"
        elif [[ "$reload" == 1 ]]; then
            "$php" "$root/watch-project.php" "$project" -- \
                "$root/Surface.app/Contents/MacOS/surface" "$project" <&0 &
            watcher=$!
            trap 'kill -TERM "$watcher" 2>/dev/null || true; wait "$watcher" || true; exit 143' TERM INT HUP
            wait "$watcher"
        else
            "$root/Surface.app/Contents/MacOS/surface" "$project"
        fi
        ;;
    build)
        [[ $# -le 3 ]] || exit 2
        exec "$php" "$root/package.php" "$root/Surface.app" "${2:-.}" "${3:-Surface.app}"
        ;;
    new)
        [[ $# == 2 && ! -e "$2" ]] || { echo "Usage: surface new <new-directory>" >&2; exit 2; }
        mkdir -p "$2"
        cp "$root/templates/app.php" "$root/templates/composer.json" "$2/"
        printf '/vendor/\n/dist/\n/.surface/\n' > "$2/.gitignore"
        ;;
    plugin)
        shift
        exec "$php" "$root/local-plugins.php" "$@"
        ;;
    studio)
        shift
        exec "$php" "$root/studio.php" "$@"
        ;;
    update|upgrade)
        shift
        exec "$php" "$root/update-sdk.php" --sdk "$root" "$@"
        ;;
    go|dev)
        shift
        exec "$php" "$root/preview-server.php" "$@"
        ;;
    --version) echo "SurfacePHP $(cat "$root/sdk-version" 2>/dev/null || echo '0.1.0')" ;;
    --nsh-api|--nsh-components)
        [[ $# -eq 1 ]] || exit 2
        exec "$root/Surface.app/Contents/MacOS/surface.bin" "$1"
        ;;
    *) echo "Usage: surface {new|run|check|build|plugin|studio|upgrade|go|dev} [project] [output.app]; check --platform android|ios; build --platform ios [--dev]; run --no-reload disables live reload" ;;
esac
