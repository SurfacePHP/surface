# Identicon

Deterministic SVG placeholder avatars. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add identicon
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\Identicon\Identicon;

require __DIR__ . '/vendor/autoload.php';

$result = Identicon::svg('local-user-42', 64);
var_dump($result);
```

Use a stable nonempty seed. The transparent image has five mirrored pixel columns and a fixed center. Size is in pixels from 1 to 4096. Collisions are possible; never use avatars to verify identity.

Run `php vendor/surfacephp/identicon/tests/api.php` to check the example and error cases.
