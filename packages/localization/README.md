# Localization

Local translations with fallback and integer plurals. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add localization
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\Localization\Localization;

require __DIR__ . '/vendor/autoload.php';

$messages = ['ru' => ['files' => ['one' => 'файл', 'few' => '{count} файла', 'many' => '{count} файлов']]];
$result = (new Localization($messages))->text('ru-RU', 'files', ['count' => 22]);
var_dump($result);
```

Lookup uses exact locale, base language, then the configured fallback. Supply plain strings or maps of plural forms (English one/other, Russian one/few/many). Placeholders take scalar values. Escape output in the target UI as needed.

Run `php vendor/surfacephp/localization/tests/api.php` to check the example and error cases.
