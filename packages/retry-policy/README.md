# Retry Policy

Capped exponential backoff and HTTP retry decisions. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add retry-policy
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\RetryPolicy\RetryPolicy;

require __DIR__ . '/vendor/autoload.php';

$policy = new RetryPolicy(retries: 3, baseMs: 100, capMs: 350);
$result = $policy->http(503, 2);
var_dump($result);
```

Use one-based failure numbers. Null means stop. Supply a random fraction for jitter, or leave at 1 for deterministic delays. A server delay above the cap stops retries. Only retry idempotent operations. The caller schedules attempts and handles cancellation.

Run `php vendor/surfacephp/retry-policy/tests/api.php` to check the example and error cases.
