# Fuzzy Search

Ranked Unicode subsequence search for command palettes. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add fuzzy-search
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\FuzzySearch\FuzzySearch;

require __DIR__ . '/vendor/autoload.php';

$result = FuzzySearch::search('мс', ['Москва', 'Минск', 'Омск'], 2);
var_dump($result);
```

Search labels by ordered characters, ignoring case. Contiguous matches and word boundaries score higher. The greedy matcher returns zero-based code point offsets for highlighting, preserving original keys and input order on ties. It does not normalize accents.

Run `php vendor/surfacephp/fuzzy-search/tests/api.php` to check the example and error cases.
