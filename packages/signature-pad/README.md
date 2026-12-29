# Signature Pad

Record pointer strokes and export a signature as SVG. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add signature-pad
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\SignaturePad\SignaturePad;

require __DIR__ . '/vendor/autoload.php';

$pad = new SignaturePad(200, 80);
$pad->stroke([[5, 35], [23, 9], [30, 45]]);
$result = $pad->svg();
var_dump($result);
```

Pass completed strokes in local canvas coordinates; bind your own pointer events. Undo removes one stroke. SVG has a transparent background. Handwriting is sensitive personal data; ask for consent before saving. This does not provide a digital signature.

Run `php vendor/surfacephp/signature-pad/tests/api.php` to check the example and error cases.
