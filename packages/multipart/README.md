# Multipart

Build binary multipart form-data requests. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add multipart
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\Multipart\Multipart;

require __DIR__ . '/vendor/autoload.php';

$form = new Multipart('example-boundary');
$form->add('title', 'Notes');
$form->add('attachment', "A\0B", 'notes.bin');
$result = $form->body();
var_dump($result);
```

Append text fields and files, then pass body and contentType to your HTTP client. Memory-backed, intended for small uploads. Field names use ASCII letters, digits, dots, underscores, brackets and hyphens. Supply plain filenames. Default boundaries are random.

Run `php vendor/surfacephp/multipart/tests/api.php` to check the example and error cases.
