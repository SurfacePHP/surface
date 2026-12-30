# SurfacePHP RC.6 packages

These 50 packages join the 34 existing plugins in the RC.6 offline catalog.
Dev Client is a separate package. Versions are pinned in [versions.json](versions.json).
Each package links to a PHP example, prerequisites and limitations.

## Added in RC.4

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

## New in RC.5

These 31 libraries use PHP only. Install them by name; no native rebuild is required for their APIs.

| Package | Use | Runtime requirements |
|---|---|---|
| [Business Calendar](business-calendar/) | Working dates and holiday-aware deadlines | PHP |
| [Color](color/) | Accessible foreground selection and sRGB color mixing | PHP |
| [Cron](cron/) | Numeric cron schedules and bounded next-run lookup | PHP |
| [Data Grid](data-grid/) | Filtered sortable pages for table models | PHP |
| [Debounce](debounce/) | Coalesce rapid input changes by key | PHP |
| [Event Bus](event-bus/) | Prioritized in-process events with one-shot listeners | PHP |
| [Event Stream](event-stream/) | Incremental Server-Sent Events decoding | PHP |
| [Feature Flags](feature-flags/) | Local percentage rollouts and per-user overrides | PHP |
| [Form Validator](form-validator/) | Field-level validation errors for PHP forms | PHP |
| [Fuzzy Search](fuzzy-search/) | Ranked Unicode subsequence search for command palettes | PHP |
| [iCalendar](icalendar/) | Export timed events as UTF-8 iCalendar files | PHP |
| [Identicon](identicon/) | Deterministic SVG placeholder avatars | PHP |
| [Input Mask](input-mask/) | Reversible Unicode masks for text inputs | PHP |
| [JSON Lines](json-lines/) | Stream JSON Lines from arbitrary byte chunks | PHP |
| [JSON Merge Patch](json-merge-patch/) | Calculate and apply JSON Merge Patch updates | PHP |
| [Localization](localization/) | Local translations with fallback and integer plurals | PHP |
| [Map Tiles](map-tiles/) | Web Mercator XYZ tile coordinates and bounds | PHP |
| [Money](money/) | Exact decimal amounts and fair integer splits | PHP |
| [Multipart](multipart/) | Build binary multipart form-data requests | PHP |
| [Rate Limiter](rate-limiter/) | Sliding-window admission with retry timing | PHP |
| [Retry Policy](retry-policy/) | Capped exponential backoff and HTTP retry decisions | PHP |
| [Signature Pad](signature-pad/) | Record pointer strokes and export a signature as SVG | PHP |
| [State Machine](state-machine/) | Explicit state transitions for finite UI flows | PHP |
| [Subtitles](subtitles/) | Generate WebVTT and SubRip caption tracks | PHP |
| [Task Queue](task-queue/) | In-memory FIFO jobs with expiring leases and delayed retries | PHP |
| [Text Diff](text-diff/) | Minimal line edits for revision previews | PHP |
| [Tree View](tree-view/) | Flatten hierarchical data for expandable lists | PHP |
| [Undo Redo](undo-redo/) | Bounded undo and redo history for editor state | PHP |
| [Unit Converter](unit-converter/) | Convert length, mass, volume, temperature and speed | PHP |
| [vCard](vcard/) | Read and write a single text contact in vCard 4.0 | PHP |
| [WAV](wav/) | Read and write canonical PCM16 WAV buffers | PHP |

## Local installation

Keep the matching release directory beside the installed SDK. For a project
previously using the 19-package test catalog, clear the additional catalog
variables before switching to the unified SDK catalog (Bash):

```bash
unset SURFACE_PLUGIN_CATALOG SURFACE_PLUGIN_CATALOG_SHA256
export SURFACE_LOCAL_RELEASE=/absolute/path/to/unpacked-release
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
library, shipped as a companion to the desktop kit. For Archive and WebSocket
rebuild native Android and iOS applications with [RC.6 mobile PHP](../docs/plugin-platforms.md#mobile-php-in-rc6).

The six mobile-only packages above require an app or custom Dev Client built
with the corresponding native modules. Stock Go lacks them. Handle immediate
exceptions as well as asynchronous failures. Calls that present system UI
belong in an active app. Do not run interactive examples during startup.

## Verification

`php packages/check.php` builds two catalogs and checks their contents. Linux
also installs each package separately and all together offline. Run
`php packages/managed.php` for SDK CLI installation, tamper rejection, retry
and removal. `packages/mobile/app.php` exercises the 50 packages over two
launches. It checks ZIP creation and extraction, WSS certificate rejection,
timeouts, reconnects, binary frames, ping/pong, cache persistence, QR output,
metadata and sensor availability. The recorder must reject a start without
permission and reject pause, resume and stop while idle. These checks leave
the microphone permission unchanged. The fixture rejects malformed print,
geocoding and contact requests before dispatch. No document is printed.
The `v1-plugins.yml` workflow includes API tests, native builds and independent
PDF and QR readers.

On Linux, run the host fixture from the repository root with PHP 8.5
(ZIP, DOM, OpenSSL, mbstring), Composer, the OpenSSL CLI and support for
unprivileged network namespaces. Install the locked SDK dependencies once
before entering the offline namespace:

```bash
composer install --no-interaction --prefer-dist
bash tests/loopback-only.sh bash packages/mobile/with-peer.sh local
```

This builds both catalogs from source, installs all 50 packages into a
temporary project and runs two PHP processes with simulated native callbacks.
ZIP operations and the loopback TLS/WebSocket exchange use real streams. The
fixture checks persistence across processes and rejects 110 altered reports.
The Android emulator and iOS simulator jobs exercise the native bridges
separately. The temporary project and TLS material are removed on exit.
