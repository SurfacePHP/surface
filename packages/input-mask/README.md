# Input Mask

Reversible Unicode masks for text inputs. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add input-mask
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\InputMask\InputMask;

require __DIR__ . '/vendor/autoload.php';

$mask = new InputMask('AA-##');
$result = $mask->format('ЯБ42');
var_dump($result);
```

Use # for an ASCII digit, A for a Unicode letter and * for either. Other characters are literals. Partial input is allowed. Parse accepts only canonical formatted prefixes. Slot characters cannot be escaped.

Run `php vendor/surfacephp/input-mask/tests/api.php` to check the example and error cases.
