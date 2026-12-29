# surfacephp/app-info

Read the running application's metadata and data directory in a SurfacePHP
native app. Install from a Composer path repository. The package uses the
SDK's NSH services and needs no additional native build.

```php
use Surface\AppInfo\AppInfo;

AppInfo::current(static function (?AppInfo $app, ?string $error): void {
    if ($app === null) {
        echo $error ?? 'Application metadata unavailable';
        return;
    }
    echo $app->displayName() ?? 'Application';
    if (($label = $app->versionLabel()) !== null) {
        echo " $label";
    }
    if ($app->development) {
        echo ' (development)';
    }
});

AppInfo::dataDirectory(static function (?string $path, ?string $error): void {
    echo $path ?? $error ?? 'No data directory';
});
```

Both calls return an NSH request ID immediately. The host completes each
request independently. `(null, null)` means the host supplied no metadata
or directory. `(null, $error)` indicates a service failure or malformed
response. Call again to retry; results are never cached.

`current()` reads `App.info` into a readonly snapshot. `id`, `name` and
`version` are nullable strings; blank fields become `null`. `build` is a
nullable non-negative integer (up to `PHP_INT_MAX`), and `development` is
a required boolean. `displayName()` falls back to `id`. `versionLabel()`
returns e.g. `1.2.0-rc.1 (42)`, `1.2.0-rc.1`, `Build 42`, or `null` when
both fields are unknown. Version text is preserved without assuming SemVer.

The mobile candidate runtime reads the metadata staged beside `main.php`
from the Android manifest or iOS Info.plist. Rebuild both the native template
and the application to pick up this support. `development` describes the
packaging mode (debug vs. release), independent of Rust optimizations.
In Surface Go and custom Dev Clients these values describe the installed
host. Older builds and desktop hosts can return `null`.

`dataDirectory()` returns the host's `App.dataDirectory` path unchanged.
The directory may need to be created before use. The plugin neither creates
it nor checks write permissions.

Run `php packages/app-info/tests/api.php` from the SDK root after Composer
install. The test uses the SDK queue with simulated native completions.
