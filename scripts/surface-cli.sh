#!/usr/bin/env bash
set -euo pipefail
export -n SURFACE_ANDROID_STORE_PASSWORD SURFACE_ANDROID_KEY_PASSWORD
unset SURFACE_DEV_CLIENT

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
fail() {
    echo "surface: $*" >&2
    exit 1
}

if [[ "${1:-}" == run || "${1:-}" == build || "${1:-}" == check ]]; then
    original_args=("$@")
    command_name="$1"
    shift
    platform=linux
    platform_set=0
    serial=""
    format=bundle
    format_set=0
    release=0
    dev_client=0
    native_flags=()
    disable_gpu=0
    without_webview=0
    live_reload=1
    positional=()
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --dev)
                [[ "$command_name" == build && "$dev_client" == 0 ]] || fail "--dev requires a mobile build"
                dev_client=1
                shift
                ;;
            --release)
                [[ "$command_name" == build && "$release" == 0 ]] || fail "Use --release once with build"
                release=1
                shift
                ;;
            --disable-gpu)
                [[ "$command_name" != check ]] || fail "--disable-gpu requires run or build"
                disable_gpu=1
                native_flags+=("$1")
                shift
                ;;
            --without-webview)
                [[ "$command_name" == build ]] || fail "--without-webview requires a Linux build"
                without_webview=1
                native_flags+=("$1")
                shift
                ;;
            --no-reload|--no-hmr)
                [[ "$command_name" == run ]] || fail "$1 is only supported for run"
                live_reload=0
                shift
                ;;
            --platform)
                [[ $# -ge 2 && "$platform_set" == 0 ]] || fail "Supply one platform"
                platform="$2"
                platform_set=1
                shift 2
                ;;
            --platform=*)
                [[ "$platform_set" == 0 ]] || fail "Supply one platform"
                platform="${1#*=}"
                platform_set=1
                shift
                ;;
            --device)
                [[ $# -ge 2 && -n "$2" && -z "$serial" ]] || fail "Supply one ADB device serial"
                serial="$2"
                shift 2
                ;;
            --format)
                [[ $# -ge 2 && "$format_set" == 0 ]] || fail "Supply one package format"
                format="$2"
                format_set=1
                shift 2
                ;;
            --format=*)
                [[ "$format_set" == 0 ]] || fail "Supply one package format"
                format="${1#*=}"
                format_set=1
                shift
                ;;
            --*) fail "Unknown option: $1" ;;
            *) positional+=("$1"); shift ;;
        esac
    done
    if [[ "$dev_client" == 1 ]]; then
        if [[ "$platform_set" == 0 ]]; then platform=android; fi
        [[ "$platform" == android && "$release" == 0 && "${SURFACE_ANDROID_UNSIGNED:-0}" != 1 ]] ||
            fail "--dev requires a non-release Android APK"
        export SURFACE_DEV_CLIENT=1
    fi
    if [[ "$command_name" == check && ( "$platform" == android || "$platform" == ios ) ]]; then
        [[ -z "$serial" && "$format_set" == 0 && ${#positional[@]} -le 1 ]] || fail "Usage: surface check [project] --platform $platform"
        export LD_LIBRARY_PATH="$root/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
        exec "$root/php.bin" "$root/mobile.php" "$platform" "${positional[0]:-.}"
    fi
    case "$platform" in
        linux|desktop)
            if [[ "$release" == 1 ]]; then
                [[ "$format" != bundle ]] || fail "Linux --release requires --format appimage, flatpak, pacman, deb or rpm"
                command -v gpg >/dev/null || fail "Linux signing requires GnuPG"
                key="${SURFACE_LINUX_GPG_KEY:-}"
                [[ "$key" =~ ^([[:xdigit:]]{40}|[[:xdigit:]]{64})$ ]] ||
                    fail "Set SURFACE_LINUX_GPG_KEY to a full signing key fingerprint"
                gpg --no-options --batch --list-secret-keys "$key" >/dev/null ||
                    fail "Signing key unavailable: $key"
            fi
            [[ -z "$serial" ]] || fail "--device is only supported for Android run"
            if [[ "$format_set" == 1 && "$command_name" != build ]]; then
                fail "--format is only supported for Linux build"
            fi
            case "$format" in
                bundle) set -- "$command_name" "${positional[@]}" ;;
                appimage|pacman|deb|rpm|flatpak)
                    [[ "${#positional[@]}" -le 2 ]] || fail "Usage: surface build [project] [output] --format $format"
                    set -- package-linux "$format" "${positional[0]:-.}" "${positional[@]:1}"
                    ;;
                *) fail "Unknown Linux package format: $format" ;;
            esac
            ;;
        android)
            [[ ${#native_flags[@]} == 0 ]] || fail "${native_flags[0]} is only supported on Linux"
            [[ "$format_set" == 0 || "$command_name" == build ]] || fail "--format requires build"
            if [[ "$format_set" == 0 ]]; then
                format=apk
                if [[ "$release" == 1 && "${positional[1]:-}" != *.apk ]]; then format=aab; fi
            fi
            [[ "$format" == apk || "$format" == aab ]] || fail "Expected --format apk or aab"
            [[ "$format" != aab || "$release" == 1 ]] || fail "AAB requires --release"
            case "$command_name" in
                build)
                    [[ -z "$serial" && "${#positional[@]}" -le 2 ]] || fail "Usage: surface build [project] [output] --platform android"
                    set -- build-android "${positional[0]:-.}" "${positional[@]:1}"
                    ;;
                run)
                    [[ "${#positional[@]}" -le 1 ]] || fail "Usage: surface run [project] --platform android [--device serial]"
                    set -- run-android "${positional[0]:-.}" "$serial"
                    ;;
            esac
            ;;
        windows|macos|ios|ipados|tvos|web)
            fail "Platform '$platform' is not supported by this SDK yet"
            ;;
        *) fail "Unknown platform: $platform" ;;
    esac
    if [[ "$command_name" == run && "$live_reload" == 1 ]]; then
        [[ "${#positional[@]}" -le 1 ]] || fail "Usage: surface run [project]"
        deploy=()
        if [[ "$platform" == android ]]; then deploy+=(--deploy); fi
        export LD_LIBRARY_PATH="$root/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
        exec "$root/php.bin" "$root/watch-project.php" "${deploy[@]}" "${positional[0]:-.}" -- \
            "$root/surface" "${original_args[@]}" --no-reload
    fi
fi

if [[ "${1:-}" != build-android && "${1:-}" != run-android && "${1:-}" != package-linux ]]; then
    export LD_LIBRARY_PATH="$root/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
    export SURFACE_AUTOLOAD="$root/sdk/autoload.php"
fi

project_path() {
    [[ -d "$1" && ( -f "$1/app.php" || -f "$1/surface.web.json" ) ]] \
        || fail "Expected a project directory containing app.php or surface.web.json: $1"
    (cd -- "$1" && pwd -P)
}

project_app_id() {
    if [[ -n "${SURFACE_APP_ID:-}" ]]; then
        printf '%s\n' "$SURFACE_APP_ID"
    else
        local digest
        digest="$(printf '%s' "$1" | sha256sum)"
        # GApplication rejects a component starting with a digit.
        digest="${digest:0:32}"
        if [[ "$digest" == [0-9]* ]]; then digest="app$digest"; fi
        printf 'dev.surfacephp.%s\n' "$digest"
    fi
}

run_web() {
    export SURFACE_PHP_BIN="$root/php.bin"
    export SURFACE_WEB_ROUTER="$root/sdk/web-router.php"
    [[ -x "$root/surface-web.bin" && -x "$SURFACE_PHP_BIN" && -f "$SURFACE_WEB_ROUTER" ]] \
        || fail "Web runtime is missing from this SDK"
    local site="${!#}"
    plugins="$(mktemp -d)"
    plugins="$(realpath -- "$plugins")"
    trap 'rm -rf -- "$plugins"' EXIT
    stage_plugins "$site" "$plugins"
    export SURFACE_PLUGIN_DIR="$plugins"
    export SURFACE_APP_ID="$(project_app_id "$site")"
    "$root/surface-web.bin" "$@"
    exit
}

web_source() {
    LD_LIBRARY_PATH="$root/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}" \
        "$root/php.bin" "$root/project.php" source "$1"
}

stage_plugins() {
    local project="$1" destination="$2"
    mkdir -p -- "$destination"
    if [[ -f "$project/vendor/composer/installed.json" ]]; then
        "$root/php.bin" "$root/plugins.php" stage "$project" linux "$destination" "$root/plugins"
    fi
}

stage_libraries() (
    local staging="$1" mode="$2" file
    local -a files=()
    local embed=1
    shopt -s nullglob dotglob
    # A third-party native plugin can depend on libphp even in Web mode.
    local -a plugins=("$staging/lib/plugins/"*)
    if [[ "$mode" == web && -f "$root/web-cli-only" && ${#plugins[@]} == 0 ]]; then
        embed=0
    fi
    for file in "$root/lib/"*; do
        [[ "$file" != "$root/lib/plugins" ]] || continue
        if [[ "$embed" == 0 && ( "$file" == "$root/lib/libphp.so" || "$file" == "$root/lib/php-dependencies.txt" ) ]]; then
            continue
        fi
        files+=("$file")
    done
    # Use copy-on-write where supported, keeping each exported file independent.
    if ((${#files[@]})); then
        cp -a --reflink=auto -- "${files[@]}" "$staging/lib/"
    fi
)

usage() {
    echo "SurfacePHP $(cat "$root/sdk-version" 2>/dev/null || echo '0.1.0')"
    cat <<'EOF'
  surface init [directory] [--native|--web|--hybrid] Interactive or explicit app setup
  surface new <directory>                  Create a PHP application
  surface plugin list                      Show the local Composer catalog
  surface plugin add|remove <name>...      Manage local packages in this project
  surface plugin sync                      Restore packages from the local catalog
  surface plugin update [--dry-run]        Upgrade managed pins to the current catalog
  surface plugin new <name> --vendor <org> --android|--feature <feature>
                                           Generate a Composer plugin
  surface plugin check <path> [--vendor <org>]  Validate a plugin package
  surface wrap <project> [--prepare] [--build-assets]
                                           Wrap an existing PHP web application
  surface run [project] [--platform linux|android] [--device serial]
                                           Run with automatic source reload
    --no-reload                            Launch once without watching
  surface check [project]                  Run headless render and event checks
  surface check [project] --platform android|ios  Validate native plugin settings without compiling
  surface build [project] [output] [--platform linux|android]
                                           Build a Linux bundle or Android APK
    Linux: --format bundle|appimage|pacman|deb|rpm|flatpak
           --release creates a detached GPG .sig for a package (SURFACE_LINUX_GPG_KEY)
    Android: --release [--format aab|apk]  Sign with your upload key (default: AAB)
    Android: --dev                         Build a project-specific preview client (debug APK)
    Linux: --without-webview               Omit WebKitGTK for native-only apps
    Linux run/build: --disable-gpu         Use software rendering for Native apps
    Package metadata: SURFACE_APP_ID, SURFACE_APP_VERSION, SURFACE_APP_LABEL
    Set SURFACE_ANDROID_APP_ID and SURFACE_ANDROID_LABEL explicitly.
    Uses the installed Android template, or the source build as a fallback.
    Set SURFACE_ANDROID_FORCE_SOURCE=1 to force the source build.
  surface --version
  surface --nsh-api                        Inspect the native NSH API catalog
  surface studio [--no-open]               Open the local dashboard
  surface upgrade [version] [--check|--rollback]
                                           Update SDK and installed Studio (alias: update)
  surface dev [project] [--host IP] [--port PORT] [--inspect]
                                           Start the Dev Client / Surface Go server (alias: go)
    --inspect                              Show UI tree, signal changes and timings in the terminal
EOF
}

case "${1:-help}" in
    --version)
        echo "SurfacePHP $(cat "$root/sdk-version" 2>/dev/null || echo '0.1.0')"
        ;;
    --nsh-api|--nsh-components)
        [[ $# -eq 1 ]] || fail "Unexpected catalog arguments"
        export LD_LIBRARY_PATH="$root/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
        exec "$root/surface.bin" "$1"
        ;;
    studio)
        shift
        exec "$root/php.bin" "$root/studio.php" "$@"
        ;;
    update|upgrade)
        shift
        exec "$root/php.bin" "$root/update-sdk.php" --sdk "$root" "$@"
        ;;
    go|dev)
        shift
        exec "$root/php.bin" "$root/preview-server.php" "$@"
        ;;
    help|--help|-h)
        usage
        ;;
    init)
        shift
        exec "$root/php.bin" "$root/project.php" init "$@"
        ;;
    plugin)
        shift
        exec "$root/php.bin" "$root/local-plugins.php" "$@"
        ;;
    new)
        [[ $# -eq 2 ]] || fail "Usage: surface new <directory>"
        [[ ! -L "$2" ]] || fail "Destination is a symbolic link: $2"
        if [[ -e "$2" ]]; then
            [[ -d "$2" ]] || fail "Destination is not a directory: $2"
            [[ -z "$(find "$2" -mindepth 1 -maxdepth 1 -print -quit)" ]] \
                || fail "Destination is not empty: $2"
        else
            mkdir -p -- "$2"
        fi
        cp -- "$root/templates/app.php" "$root/templates/composer.json" "$2/"
        printf '/vendor/\n/dist/\n/.surface/\n' > "$2/.gitignore"
        echo "Created $2"
        ;;
    wrap)
        [[ $# -ge 2 && -d "$2" ]] || fail "Usage: surface wrap <project> [--prepare] [--build-assets]"
        project="$(cd -- "$2" && pwd -P)"
        shift 2
        prepare=0
        options=()
        for option in "$@"; do
            case "$option" in
                --prepare) prepare=1 ;;
                --build-assets) options+=(--build-assets) ;;
                *) fail "Unknown wrap option: $option" ;;
            esac
        done
        "$root/php.bin" "$root/project.php" wrap "$project" "${options[@]}"
        if [[ "$prepare" == 0 ]]; then
            run_web "$project"
        fi
        ;;
    run|check)
        [[ $# -le 2 ]] || fail "Usage: surface $1 [project]"
        project="$(project_path "${2:-.}")"
        if [[ "$disable_gpu" == 1 ]]; then
            [[ ! -f "$project/surface.web.json" ]] || fail "--disable-gpu requires Native Mode"
            export SURFACE_DISABLE_GPU=1
        fi
        if [[ -f "$project/surface.web.json" ]]; then
            export SURFACE_WEB_CONFIG="$project/surface.web.json"
            source="$(web_source "$project")"
            if [[ "$1" == check ]]; then
                run_web --check "$source"
            else
                run_web "$source"
            fi
        fi
        plugins="$(mktemp -d)"
        plugins="$(realpath -- "$plugins")"
        trap 'rm -rf -- "$plugins"' EXIT
        stage_plugins "$project" "$plugins"
        export SURFACE_PLUGIN_DIR="$plugins"
        export SURFACE_APP_ID="$(project_app_id "$project")"
        cd -- "$project"
        if [[ "$1" == check ]]; then
            "$root/surface.bin" --check "$project/app.php"
        else
            "$root/surface.bin" "$project/app.php"
        fi
        ;;
    build)
        [[ $# -le 3 ]] || fail "Usage: surface build [project] [output]"
        project="$(project_path "${2:-.}")"
        output="${3:-${project}.surface}"
        parent="$(cd -- "$(dirname -- "$output")" && pwd -P)"
        output="$parent/$(basename -- "$output")"
        [[ ! -e "$output" && ! -L "$output" ]] || fail "Destination already exists: $output"
        [[ "$output" != "$project" && "$output" != "$project/"* ]] \
            || fail "Output must be outside the project directory"

        staging="$(mktemp -d "$parent/.surface-build.XXXXXX")"
        trap 'rm -rf -- "$staging"' EXIT
        mkdir -- "$staging/app" "$staging/lib"
        cp -a -- "$root/sdk" "$staging/"
        mode=native
        if [[ -f "$project/surface.web.json" ]]; then
            [[ ${#native_flags[@]} == 0 ]] || fail "${native_flags[0]} cannot build Web or Hybrid apps"
            cp -a -- "$root/surface-web.bin" "$root/php.bin" "$staging/"
            source="$(web_source "$project")"
            mode="$("$root/php.bin" "$root/project.php" mode "$project")"
            if [[ "$mode" == web ]]; then
                stage_plugins "$source" "$staging/lib/plugins"
                project_app_id "$source" > "$staging/app-id"
            fi
        fi
        if [[ "$mode" != web ]]; then
            if [[ "$disable_gpu" == 1 ]]; then touch "$staging/disable-gpu"; fi
            source_root="${SURFACE_SOURCE_ROOT:-}"
            if [[ -z "$source_root" && "$root" == */dist/surface-sdk-* && -f "$root/../../scripts/plugins.php" ]]; then
                source_root="$root/../.."
            fi
            features=full
            if [[ "${SURFACE_FULL_RUNTIME:-0}" != 1 ]]; then
                features="$("$root/php.bin" "$root/plugins.php" features "$project")"
            fi
            runner=surface-core.bin
            cargo_features="$features"
            if [[ "$without_webview" == 1 ]]; then
                [[ "$features" != full ]] || fail "--without-webview conflicts with SURFACE_FULL_RUNTIME=1"
                runner=surface-native.bin
                touch "$staging/without-webview"
            else
                cargo_features="${features:+$features,}linux-webview"
            fi
            if [[ -z "$features" && -f "$root/$runner" ]]; then
                cp -a -- "$root/$runner" "$staging/surface.bin"
            elif [[ "$features" != full && -n "$source_root" ]]; then
                source_root="$(cd -- "$source_root" && pwd -P)"
                prefix="${SURFACE_PHP_PREFIX:-$source_root/.surface/runtime}"
                target_dir="$(realpath -m "${CARGO_TARGET_DIR:-$source_root/target}")"
                SURFACE_RUNTIME_FEATURES="$features" PHP_CONFIG="$prefix/bin/php-config" PHP_LIB_DIR="$prefix/lib" \
                    CARGO_TARGET_DIR="$target_dir" \
                    CARGO_BUILD_JOBS="${CARGO_BUILD_JOBS:-1}" \
                    bash "$source_root/scripts/cargo-linux.sh" build --locked --release \
                        --bin surface --no-default-features --features "$cargo_features"
                install -m 755 "$target_dir/release/surface" "$staging/surface.bin"
                strip --strip-unneeded "$staging/surface.bin"
            elif [[ "$without_webview" == 1 ]]; then
                fail "No WebView-free runner for these features; set SURFACE_SOURCE_ROOT to build from source"
            else
                cp -a -- "$root/surface.bin" "$staging/"
            fi
            project_app_id "$project" > "$staging/app-id"
            stage_plugins "$project" "$staging/lib/plugins"
        fi
        stage_libraries "$staging" "$mode"
        cp -- "$root/app-launcher.sh" "$staging/surface"
        chmod 755 "$staging/surface"
        for license in "$root"/LICENSE "$root"/PHP-LICENSE "$root"/NSH-LICENSE; do
            if [[ -f "$license" ]]; then
                cp -- "$license" "$staging/"
            fi
        done
        # Package the source and installed dependencies, excluding local build
        # outputs (including nested Rust target directories in Composer packages),
        # version control and conventional local environment secrets.
        if [[ -f "$project/surface.web.json" ]]; then
            [[ "$output" != "$source" && "$output" != "$source/"* ]] \
                || fail "Output must be outside the website directory"
            "$root/php.bin" "$root/plugins.php" stage-project "$source" "$staging/app" "$mode"
            "$root/php.bin" "$root/project.php" bundle "$project" "$staging/app/surface.web.json"
        else
            "$root/php.bin" "$root/plugins.php" stage-project "$project" "$staging/app"
            "$root/php.bin" "$root/plugins.php" stage-info "$staging" \
                "${SURFACE_APP_LABEL:-$(basename -- "$project")}" "${SURFACE_APP_VERSION:-0.1.0}" 0
        fi
        mv -T -- "$staging" "$output"
        trap - EXIT
        echo "Built $output/surface"
        ;;
    build-android)
        [[ $# -ge 2 && $# -le 3 ]] || fail "Usage: surface build-android <project> [output]"
        project="$(project_path "$2")"
        output="${3:-${project}.${format:-apk}}"
        if [[ "${dev_client:-0}" == 1 ]]; then
            [[ -f "$project/app.php" && ! -f "$project/surface.web.json" ]] || fail "--dev requires a native project"
            output="${3:-$project.dev.apk}"
            [[ "$output" == *.apk ]] || fail "--dev requires an APK output"
        fi
        if [[ "${release:-0}" == 1 ]]; then
            source "$root/android-release.sh"
            exit 0
        fi
        [[ "$output" != *.aab ]] || fail "AAB requires --release"
        if [[ -f "$project/surface.web.json" ]]; then
            source_root="${SURFACE_SOURCE_ROOT:-$root/../..}"
            web_builder="$source_root/platform/android/web/build-apk.sh"
            if [[ -f "$root/android/web/build-apk.sh" && "${SURFACE_ANDROID_FORCE_SOURCE:-0}" != 1 ]]; then
                web_builder="$root/android/web/build-apk.sh"
            fi
            [[ -f "$web_builder" ]] || fail "Install the Android Web template or set SURFACE_SOURCE_ROOT"
            export SURFACE_WEB_CONFIG="$project/surface.web.json"
            source="$(web_source "$project")"
            exec bash "$web_builder" "$source" "$output"
        fi
        if [[ -f "$root/android/build-apk.sh" && "${SURFACE_ANDROID_FORCE_SOURCE:-0}" != 1 ]]; then
            if [[ "${dev_client:-0}" == 1 ]]; then
                grep -q 'stageDevClient(' "$root/android/prepare-app.php" || fail "Update the Android SDK template for --dev"
            fi
            exec env SURFACE_ANDROID_PROJECT="$project" SURFACE_ANDROID_OUTPUT="$output" \
                bash "$root/android/build-apk.sh"
        fi
        source="${SURFACE_SOURCE_ROOT:-$root/../..}"
        [[ -f "$source/platform/android/build-apk.sh" ]] \
            || fail "Set SURFACE_SOURCE_ROOT to the SurfacePHP source checkout with the Android build toolchain"
        if [[ "${dev_client:-0}" == 1 ]]; then
            grep -q 'stageDevClient(' "$source/platform/android/prepare-app.php" || fail "Update SURFACE_SOURCE_ROOT for --dev"
        fi
        if [[ -z "${SURFACE_PLUGIN_CACHE:-}" && -d "$root/plugins/android" ]]; then
            export SURFACE_PLUGIN_SDK_CACHE="$root/plugins"
        fi
        exec env SURFACE_ANDROID_PROJECT="$project" SURFACE_ANDROID_OUTPUT="$output" \
            bash "$source/platform/android/build-apk.sh"
        ;;
    package-linux)
        format="$2"
        project="$(project_path "$3")"
        app_id="${SURFACE_APP_ID:-$(basename "$project" | tr '[:upper:]' '[:lower:]' | sed 's/[^a-z0-9._-]/-/g')}"
        if [[ -z "${SURFACE_APP_ID:-}" && ( "$format" == appimage || "$format" == flatpak ) &&
            ! "$app_id" =~ ^[a-z_][a-z0-9_]*(\.[a-z_][a-z0-9_]*){2,}$ ]]; then
            app_id="$(project_app_id "$project")"
        fi
        version="${SURFACE_APP_VERSION:-0.1.0}"
        label="${SURFACE_APP_LABEL:-$(basename "$project")}"
        package_root="$root/linux"
        if [[ ! -d "$package_root" ]]; then
            package_root="${SURFACE_SOURCE_ROOT:-$root/../..}/platform/linux"
        fi
        case "$format" in
            appimage) suffix=AppImage; packager=appimage-flatpak ;;
            flatpak) suffix=flatpak; packager=appimage-flatpak ;;
            pacman) suffix=pkg.tar.zst; packager=pacman ;;
            deb|rpm) suffix="$format"; packager=deb-rpm ;;
        esac
        output="${4:-$(dirname "$project")/$app_id-$version.$suffix}"
        resolved="$(realpath -m -- "$output")"
        [[ "$resolved" != "$project" && "$resolved" != "$project/"* ]] || fail "Output must be outside the project directory"
        [[ ! -e "$output" && ! -L "$output" ]] || fail "Destination already exists: $output"
        [[ -f "$package_root/$packager/package.sh" ]] || fail "Packager unavailable for $format"
        staging="$(mktemp -d)"
        trap 'rm -rf -- "$staging"' EXIT
        if [[ "${release:-0}" == 1 ]]; then
            destination="$output"
            [[ ! -e "$destination.sig" && ! -L "$destination.sig" ]] || fail "Signature already exists: $destination.sig"
            output="$staging/release.$suffix"
        fi
        "$root/surface" build "$project" "$staging/bundle" "${native_flags[@]}"
        if [[ "${release:-0}" == 1 && ! -f "$project/surface.web.json" ]]; then
            LD_LIBRARY_PATH="$root/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}" \
                "$root/php.bin" "$root/plugins.php" stage-info "$staging/bundle" "$label" "$version" 1
        fi
        if [[ "$format" == pacman ]]; then
            bash "$package_root/$packager/package.sh" "$staging/bundle" "$output" "$app_id" "$version" "$label"
        else
            bash "$package_root/$packager/package.sh" "$format" "$staging/bundle" "$output" "$app_id" "$version" "$label"
        fi
        if [[ "${release:-0}" == 1 ]]; then
            gpg --no-options --local-user "$key" --detach-sign --output "$output.sig" -- "$output"
            gpg --no-options --batch --verify "$output.sig" "$output"
            mkdir -p -- "$(dirname -- "$destination")"
            mv -nT -- "$output.sig" "$destination.sig"
            [[ ! -e "$output.sig" ]] || fail "Signature already exists: $destination.sig"
            if ! mv -nT -- "$output" "$destination" || [[ -e "$output" ]]; then
                rm -f -- "$destination.sig"
                fail "Cannot publish package: $destination"
            fi
            echo "Signed package: $destination ($destination.sig)"
        fi
        ;;
    run-android)
        project="$(project_path "$2")"
        serial="$3"
        command -v adb >/dev/null || fail "ADB is required to run on Android"
        adb_args=()
        if [[ -n "${SURFACE_ADB_PORT:-}" ]]; then
            adb_args+=(-P "$SURFACE_ADB_PORT")
        fi
        if [[ -z "$serial" ]]; then
            devices="$(adb "${adb_args[@]}" devices)"
            mapfile -t online < <(awk '$2 == "device" {print $1}' <<< "$devices")
            [[ "${#online[@]}" == 1 ]] || fail "Connect one Android device or specify --device serial"
            serial="${online[0]}"
        fi
        adb_args+=(-s "$serial")
        [[ "$(adb "${adb_args[@]}" get-state)" == device ]] || fail "Android device is not online"
        : "${SURFACE_ANDROID_APP_ID:?Set SURFACE_ANDROID_APP_ID}"
        : "${SURFACE_ANDROID_LABEL:?Set SURFACE_ANDROID_LABEL}"
        staging="$(mktemp -d)"
        trap 'rm -rf -- "$staging"' EXIT
        "$root/surface" build "$project" "$staging/app.apk" --platform android
        adb "${adb_args[@]}" install -r "$staging/app.apk"
        activity=dev.surfacephp.app.SurfaceActivity
        if [[ -f "$project/surface.web.json" ]]; then
            activity=dev.surfacephp.web.WebActivity
        fi
        adb "${adb_args[@]}" shell am start -W -n "$SURFACE_ANDROID_APP_ID/$activity"
        ;;
    *)
        fail "Unknown command: $1. See surface --help."
        ;;
esac
