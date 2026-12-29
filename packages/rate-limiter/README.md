# Rate Limiter

Sliding-window admission with retry timing. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add rate-limiter
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\RateLimiter\RateLimiter;

require __DIR__ . '/vendor/autoload.php';

$window = new RateLimiter(2, 1000);
$window->acquire(0);
$window->acquire(100);
$result = $window->acquire(250);
var_dump($result);
```

Use one limiter per local stream and monotonically increasing milliseconds. A zero result consumes one slot; a positive result is the wait before retry. This in-memory window is local to the instance.

Run `php vendor/surfacephp/rate-limiter/tests/api.php` to check the example and error cases.
