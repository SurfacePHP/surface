# Color

Accessible foreground selection and sRGB color mixing. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add color
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\Color\Color;

require __DIR__ . '/vendor/autoload.php';

$result = Color::foreground('#121212');
var_dump($result);
```

Use opaque #RGB or #RRGGBB. Contrast uses WCAG relative luminance. Foreground selects black or white. Mixing interpolates the encoded channels, with ratio zero selecting the first color.

Run `php vendor/surfacephp/color/tests/api.php` to check the example and error cases.
