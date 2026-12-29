# JSON Merge Patch

Calculate and apply JSON Merge Patch updates. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add json-merge-patch
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\JsonMergePatch\JsonMergePatch;

require __DIR__ . '/vendor/autoload.php';

$original = '{"title":"Draft","old":true}';
$updated = '{"title":"Saved","tags":["a"]}';
$patch = JsonMergePatch::diff($original, $updated);
$result = JsonMergePatch::apply($original, $patch);
var_dump($result);
```

Pass JSON strings. RFC 7396 replaces arrays and removes object members on null. Diff rejects new null members because they cannot be expressed. Use strings for high-precision amounts and integers outside the PHP integer range. Depth limit 128.

Run `php vendor/surfacephp/json-merge-patch/tests/api.php` to check the example and error cases.
