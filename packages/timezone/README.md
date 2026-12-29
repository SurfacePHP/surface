# surfacephp/timezone

Install `surfacephp/timezone` from the candidate Composer catalog. PHP 8.4+
and SurfacePHP. Scheduling works offline on desktop and mobile.

```php
use Surface\Timezone\Timezone;

$times = Timezone::instants('America/New_York', '2024-11-03 01:30:00');
foreach ($times as $unix) {
    echo Timezone::at('Europe/Paris', $unix)->format(DATE_ATOM), "\n";
}
```

Use `Y-m-d H:i:s` and IANA identifiers. A clock jump may give zero instants;
a repeated wall time gives two in ascending order. Ask the user which one to
use. Invalid dates or unknown identifiers raise `InvalidArgumentException`.
Conversions use PHP's timezone database and leave its default zone unchanged.

In a native Android or iOS project rebuild the app with the plugin installed:

```php
Timezone::device()->then(
    static fn(array $zone) => printf("%s: %+d seconds\n", $zone['id'], $zone['offsetSeconds']),
    static fn(Throwable $error) => error_log($error->getMessage()),
);
```

Call again after resume or a zone change. Pass Unix seconds to `device()` to
read the device zone's offset at a specific instant. The system and PHP may
use different timezone data or aliases. Desktop callers supply an explicit
identifier; `device()` requires the mobile backend. Stock Go lacks this plugin.

Run `php packages/timezone/tests/api.php` from the SDK checkout.
