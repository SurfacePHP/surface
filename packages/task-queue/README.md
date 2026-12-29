# Task Queue

In-memory FIFO jobs with expiring leases and delayed retries. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add task-queue
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\TaskQueue\TaskQueue;

require __DIR__ . '/vendor/autoload.php';

$queue = new TaskQueue();
$queue->enqueue('thumb', ['image' => 42]);
$job = $queue->claim(0, 100);
$result = $queue->finish('thumb', $job['token'], 10, retryAt: 50);
var_dump($result);
```

Use monotonic integer times and one consistent time unit. Claim returns a token, attempt number and lease deadline. Finish before expiry, optionally specifying a retry time. Stale acknowledgements fail. Make handlers idempotent. Jobs do not survive process exit.

Run `php vendor/surfacephp/task-queue/tests/api.php` to check the example and error cases.
