#!/usr/bin/env bash
# Sourced after plugin selection. Each build sees only its own static frameworks.
records="$(php "$root/platform/apple/plugins/libraries.php" "$project")"
slice=ios-arm64
if [[ -n "$suffix" ]]; then slice=ios-arm64_x86_64-simulator; fi
while read -r kind name digest url; do
    case "$kind" in
        libraries) PHP_LINK_LIBS+=" $name" ;;
        frameworks) PHP_LINK_LIBS+=" framework=$name" ;;
        weakFrameworks) export SURFACE_APPLE_WEAK_FRAMEWORKS="${SURFACE_APPLE_WEAK_FRAMEWORKS:-} $name" ;;
        xcframeworks)
            if [[ -z "${SURFACE_APPLE_FRAMEWORKS:-}" ]]; then
                mkdir -p "$plugin_build"
                SURFACE_APPLE_FRAMEWORKS="$(mktemp -d "$plugin_build/frameworks.XXXXXXXX")"
                export SURFACE_APPLE_FRAMEWORKS
                trap 'rm -rf "$SURFACE_APPLE_FRAMEWORKS"' EXIT
                swiftc="$(xcrun --sdk "$sdk" --find swiftc)"
                export SURFACE_APPLE_SWIFT_LIBS="${swiftc%/bin/swiftc}/lib/swift/$sdk"
            fi
            archive="$plugin_build/$digest.zip"
            if [[ ! -f "$archive" ]]; then
                part="$SURFACE_APPLE_FRAMEWORKS/$digest.part"
                curl --proto '=https' -fsSL --retry 2 "$url" -o "$part"
                echo "$digest  $part" | shasum -a 256 -c -
                mv "$part" "$archive"
            fi
            echo "$digest  $archive" | shasum -a 256 -c -
            path="$name.xcframework/$slice/$name.framework"
            unzip -oq "$archive" "$path/*" -d "$SURFACE_APPLE_FRAMEWORKS"
            ln -s "$path" "$SURFACE_APPLE_FRAMEWORKS/$name.framework"
            PHP_LINK_LIBS+=" framework=$name"
            ;;
    esac
done <<< "$records"
