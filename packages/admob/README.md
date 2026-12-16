# SurfacePHP AdMob

Development package for native Android and iOS apps. Use the builder from
this checkout; the released 0.4.1 builder lacks Google SDK integration.
Surface Go does not include the ads SDK.

From a SurfacePHP project, install a **copy** of the local package (the
mobile builders require plugin sources inside `vendor`):

```bash
composer config repositories.admob '{"type":"path","url":"/absolute/path/to/SurfacePHP/packages/admob","options":{"symlink":false,"versions":{"surfacephp/admob":"dev-main"}}}'
composer require surfacephp/admob:dev-main
```

For Android, use JDK 17 or 21 and Gradle 8.14.5 on PATH (or set `GRADLE`
to the executable). The first build downloads Google Mobile Ads from Google Maven.
With the updated Android template, build a demo using Google's test app ID:

```bash
export SURFACE_ANDROID_APP_ID=dev.example.ads SURFACE_ANDROID_LABEL=Ads
export SURFACE_ADMOB_APP_ID=ca-app-pub-3940256099942544~3347511713
surface build . ../ads.apk --platform android
```

For iOS, set `SURFACE_ADMOB_APP_ID=ca-app-pub-3940256099942544~1458002511`
before running `platform/apple/build-app.sh` on macOS with Xcode. The builder
downloads and verifies the Google Mobile Ads and User Messaging Platform frameworks.

## PHP

Resolve applicable consent choices before initialization. The plugin does
not display a consent form. Use the normal project autoloader and event loop.

```php
use Surface\AdMob\AdMob;

$error = static fn (Throwable $e) => error_log($e->getMessage());
AdMob::initialize()->then(static function () use ($error) {
    AdMob::banner()->then(static fn () => error_log('Banner loaded'), $error);
}, $error);
```

Reserve 50 points/dp at the bottom for the 320×50 overlay. Call
`AdMob::hideBanner()` to remove it. Android removes it when the host stops.
Call `AdMob::interstitial()` at a natural break or `AdMob::rewarded()` from
an opt-in button. Both requests resolve on dismissal:

```php
AdMob::rewarded()->then(static function (array $result) {
    if ($result['earned']) {
        // Credit $result['amount'] of $result['type'] here.
    }
}, $error);
```

Omitting the unit ID always requests a Google demo ad. For production,
replace the build-time app ID (`~`) and pass each platform's own ad unit ID
(`/`) to `banner`, `interstitial` or `rewarded`.
