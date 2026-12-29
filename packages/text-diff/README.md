# Text Diff

Minimal line edits for revision previews. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add text-diff
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\TextDiff\TextDiff;

require __DIR__ . '/vendor/autoload.php';

$result = TextDiff::lines("one\ntwo", "one\nthree");
var_dump($result);
```

The returned [operation, line] pairs use = for unchanged, - for deletion and + for insertion. LF terminators are retained including any preceding CR. Limit 10000 lines per input and 500000 line pairs. Intended for small notes and configuration previews.

Run `php vendor/surfacephp/text-diff/tests/api.php` to check the example and error cases.
