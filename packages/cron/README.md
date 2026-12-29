# Cron

Numeric cron schedules and bounded next-run lookup. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add cron
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\Cron\Cron;

require __DIR__ . '/vendor/autoload.php';

$schedule = new Cron('*/15 9-17 * * 1-5');
$now = new DateTimeImmutable('2026-01-02 09:05 UTC');
$result = $schedule->next($now)?->format('H:i');
var_dump($result);
```

Use minute, hour, day of month, month and weekday (Sunday 0 or 7). Supports lists, ranges, stars and steps on ranges or stars. Day fields combine with OR when neither starts with a star, AND otherwise. Search strictly after the input for up to the given number of minutes, default 1440. No background worker.

Run `php vendor/surfacephp/cron/tests/api.php` to check the example and error cases.
