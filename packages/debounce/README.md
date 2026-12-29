# Debounce

Coalesce rapid input changes by key. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add debounce
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\Debounce\Debounce;

require __DIR__ . '/vendor/autoload.php';

$changes = new Debounce(100, 150);
$changes->push('search', 'a', 0);
$changes->push('search', 'ab', 80);
$result = $changes->drain(150);
var_dump($result);
```

Feed monotonic integer milliseconds. Call drain on each UI tick; the latest value per key is returned once the quiet interval or optional maximum wait elapses. Flush on save or cancel on unmount. State lives in this instance.

Run `php vendor/surfacephp/debounce/tests/api.php` to check the example and error cases.
