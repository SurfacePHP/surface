# SurfacePHP for Apple Silicon · release candidate

Use a native Apple Silicon session on macOS 14 or later. Extract the whole
kit, then keep it in a permanent directory for local updates, native libraries
and packages. `versions.json` lists the source, SDK, Studio and package pins.
The binaries have development signatures. They have not been notarized.
If macOS policy blocks a downloaded executable, use a local build from the
matching sources in a development environment.

[Release notes](docs/release-1.0.0.md) · [Migration](docs/migration-1.0.md) · [Compatibility](docs/compatibility.md)

## Install and launch

From the extracted directory, use a fresh workspace:

```sh
shasum -a 256 -c SHA256SUMS
read -r version digest < install-macos-arm64.txt
base="$HOME/SurfacePHP-$version"
SURFACE_INSTALL_DIR="$base/sdk" sh install.sh --from "$PWD"
cli="$base/sdk/surface"
"$cli" --version
"$cli" plugin list
SURFACE_STUDIO_DATA="$base/studio" "$cli" studio --no-open
```

Open <http://127.0.0.1:8731/>. Use **New project** and **Run locally**.
Stop Studio with Ctrl+C. Use local builds; the remote build template
requires a separately signed release channel.

To test the [shortcut recorder](examples/nsh-shortcut.php) after stopping
Studio, run `"$cli" run examples/nsh-shortcut.php` from the extracted kit.
Focus the input, press a shortcut and use Backspace to clear it.

With the same shell variables:

```sh
work="$(mktemp -d)"
"$cli" new "$work/App"
"$cli" check "$work/App"
"$cli" build "$work/App" "$work/Counter.app"
codesign --verify --deep --strict "$work/Counter.app"
open "$work/Counter.app"
```

The offline catalog includes 34 plugins and the separate Dev Client. In a
new project directory, run `"$cli" plugin add device` and see
`vendor/surfacephp/device/README.md` for the PHP API.

## Apple plugin checks

With Python 3.11+ and Xcode, run these from the kit directory in a test
account. The first checks local sources. The second builds and probes
macOS libraries. The last uses a new, disposable iOS Simulator with
mock coordinates and synthetic data. It requires an installed compatible
iOS 17+ runtime.

```sh
reports="$(mktemp -d)"
python3 -B checks/macos-probes.py --check-sources --report "$reports/sources.json"
python3 -B checks/macos-probes.py --report "$reports/mac.json"
python3 -B checks/ios-probes.py --report "$reports/simulator.json"
```

The probes exercise native interfaces directly. Device permissions,
physical hardware and App Store distribution need separate acceptance.
