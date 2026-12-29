# Map Tiles

Web Mercator XYZ tile coordinates and bounds. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add map-tiles
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\MapTiles\MapTiles;

require __DIR__ . '/vendor/autoload.php';

$result = MapTiles::tile(0, 0, 3);
var_dump($result);
```

Use latitude then longitude in degrees and zoom 0–30. Tile returns [x,y]. Bounds returns [west,south,east,north]. Latitude clamps at the Mercator limits. The eastern edge belongs to the last column. No tile downloads.

Run `php vendor/surfacephp/map-tiles/tests/api.php` to check the example and error cases.
