# Money

Exact decimal amounts and fair integer splits. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add money
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\Money\Money;

require __DIR__ . '/vendor/autoload.php';

$minor = Money::parse('10.01');
$result = array_map(fn($part) => Money::format($part), Money::split($minor, 3));
var_dump($result);
```

Use signed integer minor units and a scale from 0 to 9 (default 2). Decimal strings use a dot. Excess precision and overflow are errors. Split distributes remaining units to the first recipients, also for refunds. Keep currency metadata in your app.

Run `php vendor/surfacephp/money/tests/api.php` to check the example and error cases.
