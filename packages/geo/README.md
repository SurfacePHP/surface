# surfacephp/geo

Install `surfacephp/geo` from the candidate Composer catalog. PHP 8.4+ and
SurfacePHP. Local calculations use no network, API keys or location permission.

```php
use Surface\Geo\Geo;

$route = [[51.5074, -0.1278], [48.8566, 2.3522]];
$metres = Geo::distance(...$route);
$degrees = Geo::bearing(...$route);
$encoded = Geo::encode($route, 6);
$points = Geo::decode($encoded, 6);
```

Use `[latitude, longitude]` in degrees, in that order. Distance uses a
6371008.8 m sphere. The initial bearing is clockwise from north or `null` for
coincident or antipodal points. These are approximations for mapping.
Polyline precision defaults to 5; use 6 on both sides for polyline6.
Encoding rounds coordinates. Malformed strings, non-finite coordinates and
out-of-range values raise `InvalidArgumentException`; more than 100000
points raises `LengthException`.

Run `php packages/geo/tests/api.php` from the SDK checkout.
