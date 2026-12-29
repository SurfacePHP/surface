# Business Calendar

Working dates and holiday-aware deadlines. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add business-calendar
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\BusinessCalendar\BusinessCalendar;

require __DIR__ . '/vendor/autoload.php';

$calendar = new BusinessCalendar(['2026-01-05']);
$friday = new DateTimeImmutable('2026-01-02 09:00 UTC');
$result = $calendar->shift($friday, 1)->format('Y-m-d');
var_dump($result);
```

Pass local dates as YYYY-MM-DD and weekend days as ISO weekday numbers. Shift excludes the starting day; zero keeps it. Supply your own holidays. Dates follow the input time zone and its clock changes.

Run `php vendor/surfacephp/business-calendar/tests/api.php` to check the example and error cases.
