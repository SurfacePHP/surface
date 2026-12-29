# SurfacePHP v1 candidate packages

The `ci/v1-plugins` branch tests these packages separately from the released
SDK and stock Go. Versions are pinned in [versions.json](versions.json).
Each package links to a PHP example, prerequisites and limitations.

| Package | Use | Runtime requirements |
|---|---|---|
| [App Info](app-info/) | Name, version, build, data directory | NSH application host |
| [Archive](archive/) | ZIP creation, inspection and extraction | `ext-zip` |
| [Audio Recorder](audio-recorder/) | Foreground microphone recording, pause, resume, cancel | Android/iOS, microphone permission |
| [Battery](battery/) | Level and charging state | Native backend; hardware may be absent |
| [Cache](cache/) | Expiration and eviction | Surface Storage |
| [CSV](csv/) | Import and export tabular data | PHP |
| [Geo](geo/) | Distance, bearing, polyline and polyline6 | PHP |
| [Geocoding](geocoding/) | Search and reverse geocoding | Android/iOS system provider |
| [Image Cropper](image-cropper/) | Pixel rectangle to PNG | Android/iOS |
| [In-App Review](in-app-review/) | Request a prompt or open the listing | Android Play Review (Gradle), iOS StoreKit |
| [Path Provider](path-provider/) | Data, cache and temporary directories | PHP desktop, native Android/iOS |
| [PDF](pdf/) | Paginated text reports | PHP; supply a static TrueType font for BMP text beyond ASCII |
| [Preferences](preferences/) | Persistent per-profile values | Surface Storage |
| [Printing](printing/) | System PDF print dialog | Android/iOS |
| [QR Generator](qr-generator/) | Matrix and SVG output | PHP |
| [Sensors](sensors/) | Accelerometer and gyroscope samples | Android/iOS with available sensors |
| [Timezone](timezone/) | Schedule across DST changes | PHP; device zone lookup on native Android/iOS |
| [URL Launcher](url-launcher/) | Request an external URL handler | NSH application host |
| [WebSocket](websocket/) | Poll-driven client | `ext-filter`, `ext-openssl` |

## Local installation

In a trusted checkout of this branch, use PHP 8.4+ with ZIP enabled. Create
a fresh additional catalog and pin its digest (Bash):

```bash
TZ=UTC php -d date.timezone=UTC scripts/package-catalog.php dist/candidates --additional packages/versions.json
export SURFACE_PLUGIN_CATALOG="$PWD/dist/candidates"
export SURFACE_PLUGIN_CATALOG_SHA256="$(php -r 'echo hash_file("sha256", "dist/candidates/catalog.json");')"
```

From a project managed by the matching SDK, keep the base release directory
available via `SURFACE_LOCAL_RELEASE`. Then run:

```bash
surface plugin list
surface plugin add csv geo pdf path-provider timezone
surface plugin update --dry-run
```

Load the project's `vendor/autoload.php`. Rebuild native apps or a custom
Dev Client for new platform code. Desktop Battery requires a separately built
library. Mobile PHP in RC.3 lacks ZIP and OpenSSL; omit Archive and WebSocket
from native Android and iOS builds.

The six mobile-only packages above require an app or custom Dev Client built
with the corresponding native modules. Stock Go lacks them. Handle immediate
exceptions as well as asynchronous failures. Calls that present system UI
belong in an active app. Do not run interactive examples during startup.

## Verification

`php packages/check.php` builds two catalogs and checks their contents. Linux
also installs each package separately and all together offline. Run
`php packages/managed.php` for SDK CLI installation, tamper rejection, retry
and removal. [Mobile probes](mobile/app.php) exercise seventeen candidates over
two launches, including capability-only checks for external services and
permission-sensitive operations. The [workflow](../.github/workflows/v1-plugins.yml) includes
the API tests, native builds and independent PDF and QR readers.
