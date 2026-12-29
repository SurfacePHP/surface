# surfacephp/geocoding

Run `surface plugin add geocoding` from the candidate catalog and rebuild for
Android or iOS. This uses the system geocoder. It may transmit addresses
and coordinates to the OS provider. Get user consent and avoid sending
queries on every keystroke. The package never reads the device location.

```php
use Surface\Geocoding\Geocoding;

$show = static function (array $matches): void {
    foreach ($matches as $match) {
        printf("%s: %.5f, %.5f\n", $match['label'], $match['latitude'], $match['longitude']);
    }
};
$fail = static fn(Throwable $e) => error_log($e->getMessage());
Geocoding::search('Tokyo Station', 'ja-JP')->then($show, $fail);
// Alternatively: Geocoding::reverse(35.6812, 139.7671, 'en')->then($show, $fail);
```

`available()` checks for the API/provider only. Search and reverse lookup
return up to five matches, each with `latitude`, `longitude`, `label` and
`countryCode`. A label or country code may be empty. No match yields `[]`.
Locale is a language tag hint. Only one lookup may run. `timeoutMs` defaults
to 10000 (500–30000). Handle `unavailable`, `busy`, `timeout` and `cancelled`.
`cancel()` or leaving the foreground ends delivery; Android can still finish
an already submitted lookup. Late results are ignored.

`php packages/geocoding/tests/api.php` uses simulated responses. Mobile probes
check the provider and idle cancellation without sending a query.
