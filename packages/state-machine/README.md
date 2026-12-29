# State Machine

Explicit state transitions for finite UI flows. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add state-machine
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\StateMachine\StateMachine;

require __DIR__ . '/vendor/autoload.php';

$flow = new StateMachine('draft', ['draft' => ['save' => 'done'], 'done' => []]);
$result = $flow->send('save');
var_dump($result);
```

Map state names to event and target pairs. Declare terminal states with empty maps. Use nonnumeric names. Invalid graphs are rejected at construction; unavailable events throw LogicException without changing state.

Run `php vendor/surfacephp/state-machine/tests/api.php` to check the example and error cases.
