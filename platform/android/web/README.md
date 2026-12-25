# Android Web Mode feasibility

Separate `android.app.Activity` using the system WebView; no NSH view/JNI or remote web service is needed. Keep the existing NSH activity and embed PHP build unchanged for native mode.

## Proposed architecture

1. Package the application and Composer `vendor/` as assets; extract to an app-private versioned directory. Only the framework's `public/` is the document root. Keep persistent application state, SQLite databases, Symfony cache/logs or Laravel `storage/` in writable app-private directories outside the versioned assets. Do not regenerate the framework application key on every start.
2. Build PHP CLI (including cli-server SAPI) independently of libphp. Install the Android PIE executable as `lib/<ABI>/libsurface_php_cli.so` in the APK. With `android:extractNativeLibs="true"`, launch the absolute filename in `ApplicationInfo.nativeLibraryDir` using `ProcessBuilder`, not from an extracted asset in files/cache (Android 10+ prevents execution of writable app data for modern targets). Statically link additional PHP dependency libraries where possible, or package matching ABI shared dependencies alongside it.
3. Own the process in application-scoped lifecycle state, not each Activity recreation. Start `php -c <private php.ini> -S 127.0.0.1:<port> -t <public> <router.php>` without shell interpolation, in the application directory, with explicit writable `TMPDIR`, upload and session paths. Disable `PHP_CLI_SERVER_WORKERS` and drain child output asynchronously. Use a background readiness check, fail visibly on bind failure, restart on process death, stop on explicit app shutdown. Never bind to a wildcard or LAN interface.
4. Launch WebView only after readiness. Declare the normal `INTERNET` permission, and permit cleartext HTTP to `127.0.0.1` only through a network security config (base cleartext denied). WebView honors network security config on modern Android. Restrict navigation to the exact origin, forbid arbitrary file/content URLs, mixed content and untrusted JS interfaces. Enable JavaScript, DOM storage and cookies when needed by the framework. Real HTTP provides POST, raw request bodies, upload files, native PHP request startup/shutdown, response headers/statuses, redirects, and browser cookies. `WebViewClient.shouldInterceptRequest` alone cannot substitute for HTTP because `WebResourceRequest` exposes method and headers but **not request body**, and `WebResourceResponse` cannot represent redirects.
5. The PHP router authenticates every request before either returning `false` for an explicitly allowed existing public asset or including `public/index.php` with appropriate front controller server variables. No PHP source should be exposed through static serving. Loopback is device-wide, not app-private: choose a fresh OS-assigned/random port with collision handling, use a high-entropy launch secret seeded through WebView's cookie manager (wait for completion before navigation), validate Host and Origin on state-changing requests; cookie path `/`, HttpOnly and SameSite=Strict. Reject unexpected origins and external navigation; do not rely on random ports, localhost or CORS alone. A loopback HTTP cookie cannot provide general HTTPS security guarantees; apps relying on secure cookies/OAuth/service-worker behavior need separate compatibility tests.

PHP's bundled server is a **development server**, single-threaded by default. It provides useful framework semantics but must not be sold as a general production HTTP server; self-HTTP calls or concurrent long requests can block. Test static MIME/range support, uploads, redirects, cookies, and parallel/subresource requests before claiming broad compatibility. A hardened production alternative is a loopback HTTP library + dedicated custom PHP SAPI, implementing request info, body reader, cookies, headers, status, request startup/shutdown and clean isolation for every request. Existing embed SAPI primarily executes scripts and does not implement these HTTP semantics. A WebView asset-loader/interception-only solution is insufficient for transparent arbitrary PHP frameworks.

## Extension work

Composer platform requirements of the bundled app are authoritative. SQLite requires `pdo_sqlite`/`sqlite3`; never depend on Android's private SQLite library. Applications using SQLite, libcurl, ICU/intl, iconv or zlib need additional ABI-specific builds. Do not use host pkg-config results or unsupported private Bionic libraries.

## Isolated CLI build

Dynamic JavaScript evaluation is blocked by default. For Livewire 3 with the
standard Alpine evaluator, set `SURFACE_ANDROID_WEB_ALLOW_EVAL=1` when running
`build-apk.sh`. This adds `'unsafe-eval'` to the script policy for the whole app.

```sh
ANDROID_NDK_HOME=/path/to/android-ndk-r25c bash platform/android/web/build-cli.sh x86_64
ANDROID_NDK_HOME=/path/to/android-ndk-r25c bash platform/android/web/build-cli.sh arm64-v8a
```

Uses the same pinned PHP 8.5.12 archive and API 33 compiler as `../build-php.sh`, reuses the existing Bionic workarounds, and enables CLI, sessions, mbstring with mbregex, fileinfo, PDO, DOM, XML and OpenSSL. The script verifies and statically builds OpenSSL 3.5.10, libxml2 2.15.4 and Oniguruma 6.9.10. Set `OPENSSL_SOURCE_ARCHIVE`, `LIBXML_SOURCE_ARCHIVE` and `ONIG_SOURCE_ARCHIVE` for offline sources. Output defaults to `.surface/android/web-php/<ABI>/install/lib/libsurface_php_cli.so` under the repository root; override `ANDROID_PHP_WORK` for a separate build.

Android Web Mode flushes persistent cookies on navigation and stop, and clears session-only cookies at process startup. File input uses the Android document picker. The PHP limits are 64 MiB per file and 72 MiB per POST. Use repeatable same-origin GET routes for downloads: the user chooses a destination and the host fetches the content again with the app cookies and redirects disabled. One-shot URLs, POST responses and blob downloads are not supported.

### Verified compile/package evidence (2026-12-03)

Both ABI builds completed successfully with NDK r25c, API 33. `llvm-readelf` reported:

| ABI | ELF Type | Machine | Interpreter | Flags | NEEDED |
|---|---|---|---|---|---|
| x86_64 | DYN | AMD x86-64 | `/system/bin/linker64` | NOW PIE | libm, libdl, libc |
| arm64-v8a | DYN | AArch64 | `/system/bin/linker64` | NOW PIE | libm, libdl, libc |

Unstripped outputs are ~44 MiB each. The isolated x86_64 probe APK also compiled with Android SDK 36 and verified as APK Signature Scheme v3:

```sh
ANDROID_NDK_HOME=/path/to/android-ndk-r25c bash platform/android/web/build-probe-apk.sh \
  .surface/android/web-php/x86_64/install/lib/libsurface_php_cli.so \
  "$PWD/.surface/surfacephp-web-probe.apk"
```

The probe (`dev.surfacephp.webprobe`) starts the packaged executable directly from `nativeLibraryDir` and checks GET, POST form and raw body, 201, cookies and session round trip, 303 Location, static responses, then loads the PHP response in system WebView. This fixture is intentionally not an authenticated production server. Runtime verification requires the parent-coordinated private emulator; do not install it on a user phone.

## Web APK packager (plain PHP)

The separate `WebActivity` and packager are implemented. Build the two CLI ABIs first as above, then:

```sh
export ANDROID_NDK_HOME="$ANDROID_HOME/ndk/25.2.9519653"
export SURFACE_ANDROID_APP_ID=dev.surfacephp.webfixture
export SURFACE_ANDROID_LABEL='Surface Web Fixture'
export SURFACE_ANDROID_KEYSTORE="$PWD/.surface/surface-web-debug.keystore"
bash platform/android/web/build-apk.sh tests/fixtures/web "$PWD/.surface/surfacephp-web-fixture.apk"
```

- CLI interface: `build-apk.sh <project> <output.apk> [arm64-v8a|x86_64 ...]`; defaults to both. `SURFACE_ANDROID_WEB_CLI_ROOT` overrides the prebuilt tree (`<root>/<abi>/install/lib/libsurface_php_cli.so`). `SURFACE_ANDROID_WEB_ROUTER` and `SURFACE_ANDROID_WEB_VERIFY` override paths to the shared runtime router and symbol validator for SDK integration. APK signing uses `SURFACE_ANDROID_KEYSTORE` or `$HOME/.android/debug.keystore`, Android debug credentials only.
- Accepts `surface.web.json` (`mode: web`, relative `public`, relative `entry`) or falls back to `public/index.php`. APK output must be outside the project. Packages the supplied project including Composer dependencies and empty directories; skips `.git`, `.surface`, `node_modules`. Symlinks are rejected. Only package distributable projects: APK assets are not a secret store.
- Extracts project archive to `files/projects/<archive SHA-256>/`; avoids overwriting it on subsequent launches. `SURFACE_DATA_DIR` and `HOME` point to `files/data/`, PHP sessions to `files/data/sessions/`; PHP temporary and upload data use cache. Application code can explicitly use the data directory for state across updates; framework-specific path setup is not provided. Versioned project data is retained but not migrated on APK updates.
- Uses shared hardened router (exact Host, token cookie, Origin/Sec-Fetch-Site checks, hidden paths and sensitive extensions). Android wrapper adds same-origin CSP, including form/fetch restrictions; WebView also rejects external navigation and resource requests, disables file/content access, mixed content and third-party cookies. Launch secret is passed directly to `CookieManager`, not in the browser URL. Startup confirms PHP's own bind message before sending cookies; process output is drained without logging request URLs. PHP is started with `-n -d opcache.enable=0`: on the emulator PHP 8.5.12 otherwise failed with `Error Cannot create lock - Permission denied (13)` because OPcache is built into PHP.
- One child per singleTask activity; common configuration changes do not recreate it. Child is killed on activity destruction; unexpected child exit surfaces an error (relaunch to retry). Android force-stop was observed to terminate both app and child. No background Android service or production PHP server is included.

### Private emulator verification

Only the designated emulator was used (`adb -P 5038 -s emulator-5560`); no USB phone actions.

1. Signed probe APK installed; after disabling OPcache, logcat reported `PROBE PASS: Android packaged executable, GET, POST/body/form, cookie/session, redirect and static file`. Screenshot OCR: `SurfacePHP WebView ready 8.5.12 cli-server`.
2. Actual dual-ABI fixture APK built/signed (8.1 MiB). API 33 symbols: ARM64 274 strong imports, x86_64 272, all resolve. APK Signature Scheme v3 verified. Install/start:

```sh
adb -P 5038 -s emulator-5560 install -r "$PWD/.surface/surfacephp-web-fixture.apk"
adb -P 5038 -s emulator-5560 shell am start -n dev.surfacephp.webfixture/dev.surfacephp.web.WebActivity
adb -P 5038 -s emulator-5560 logcat -d -s SurfaceWeb
```

3. Real WebView screenshot showed CSS and `Frontend JavaScript ready`, `Saved: none`, `Submissions: 0`. Entered form value by emulator input and submitted twice; screenshot showed `Saved: second`, `Submissions: 2`. After force-stop and updated APK with the shared hardened router + local-only CSP, page still showed session data (`Saved: second`, `Submissions: 2`). Third actual WebView POST succeeded under the hardened policy (`Saved: hardening`, `Submissions: 3`), confirming form CSRF, cookie/session, 303 redirect and JS.
4. `adb -P 5038 -s emulator-5560 shell am force-stop dev.surfacephp.webfixture` removed both app and PHP child from `ps -A`. Probe also stopped. See `tests/web-frameworks/README.md` for the separate x86_64 framework acceptance tests.
