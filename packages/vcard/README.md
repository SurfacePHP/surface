# vCard

Read and write a single text contact in vCard 4.0. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add vcard
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\VCard\VCard;

require __DIR__ . '/vendor/autoload.php';

$card = VCard::export('Alex, Jr.', ['+12025550123'], ['alex@example.org']);
$result = VCard::read($card);
var_dump($result);
```

Round-trip formatted name, phone numbers, email addresses and a note. Newlines normalize to LF. The reader targets this exporter’s text subset, ignores unrelated properties and does not import attachments or modify system contacts.

Run `php vendor/surfacephp/vcard/tests/api.php` to check the example and error cases.
