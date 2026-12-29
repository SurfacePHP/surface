# iCalendar

Export timed events as UTF-8 iCalendar files. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add icalendar
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\ICalendar\ICalendar;

require __DIR__ . '/vendor/autoload.php';

$calendar = new ICalendar();
$start = new DateTimeImmutable('2026-03-10 15:00 +03:00');
$calendar->add('demo@example.org', 'Team, meeting', $start, $start->modify('+1 hour'));
$result = $calendar->export($start);
var_dump($result);
```

Supply a unique stable UID, start and end in any time zone, and the creation timestamp. Output contains UTC VEVENT records at whole-second precision with escaped fields and folded lines. This exporter does not create system calendar entries.

Run `php vendor/surfacephp/icalendar/tests/api.php` to check the example and error cases.
