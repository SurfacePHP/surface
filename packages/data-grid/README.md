# Data Grid

Filtered sortable pages for table models. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add data-grid
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\DataGrid\DataGrid;

require __DIR__ . '/vendor/autoload.php';

$rows = [['id' => 1], ['id' => 3], ['id' => 2]];
$result = DataGrid::page($rows, ['id' => 'desc'], size: 2);
var_dump($result);
```

Supply in-memory associative rows and one-based page numbers. Use homogeneous scalar values per sort key; strings sort bytewise. Ties retain input order and missing values sort last. Filtering precedes sorting. The result includes the filtered total.

Run `php vendor/surfacephp/data-grid/tests/api.php` to check the example and error cases.
