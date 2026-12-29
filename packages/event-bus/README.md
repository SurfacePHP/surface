# Event Bus

Prioritized in-process events with one-shot listeners. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add event-bus
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\EventBus\EventBus;

require __DIR__ . '/vendor/autoload.php';

$bus = new EventBus();
$token = $bus->on('save', fn($name) => "Saved $name");
$bus->on('save', fn() => 'prepare', priority: 1, once: true);
$result = $bus->emit('save', 'Notes');
var_dump($result);
```

Emit synchronously. Higher priorities run first, ties follow registration order. New subscriptions wait for the next emission. Removal takes effect immediately; once listeners detach before invoking the callback. Exceptions propagate to the caller.

Run `php vendor/surfacephp/event-bus/tests/api.php` to check the example and error cases.
