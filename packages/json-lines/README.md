# JSON Lines

Stream JSON Lines from arbitrary byte chunks. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add json-lines
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\JsonLines\JsonLines;

require __DIR__ . '/vendor/autoload.php';

$chunks = ["{\"id\":1}\ntr", "ue\n"];
$result = iterator_to_array(JsonLines::decode($chunks));
var_dump($result);
```

Iterate encoded records or decoded values lazily. Blank lines fail with a one-based line number. Each input line is limited to 1 MiB by default. Objects become stdClass, oversized integers become strings. Maximum decode depth is 128.

Run `php vendor/surfacephp/json-lines/tests/api.php` to check the example and error cases.
