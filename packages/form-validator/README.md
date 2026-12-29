# Form Validator

Field-level validation errors for PHP forms. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add form-validator
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\FormValidator\FormValidator;

require __DIR__ . '/vendor/autoload.php';

$rules = ['name' => ['required', 'min:2'], 'email' => ['email']];
$result = FormValidator::errors(['name' => '李', 'email' => 'a@b.co'], $rules);
var_dump($result);
```

Assign lists of rules: required, accepted, email (basic shape), integer (decimal syntax), same:field and min:N or max:N for string length in Unicode code points. Empty optional fields skip checks except accepted. Validate values again at the server boundary.

Run `php vendor/surfacephp/form-validator/tests/api.php` to check the example and error cases.
