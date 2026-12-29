# Undo Redo

Bounded undo and redo history for editor state. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add undo-redo
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\UndoRedo\UndoRedo;

require __DIR__ . '/vendor/autoload.php';

$history = new UndoRedo('draft', 2);
$history->commit('edited');
$history->undo();
$result = $history->value();
var_dump($result);
```

Store immutable values or arrays by value. Objects are retained by reference. Commit skips identical values and discards redo after a new edit. Undo and redo return false at history boundaries.

Run `php vendor/surfacephp/undo-redo/tests/api.php` to check the example and error cases.
