# Event Stream

Incremental Server-Sent Events decoding. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add event-stream
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\EventStream\EventStream;

require __DIR__ . '/vendor/autoload.php';

$stream = new EventStream();
$chunks = ["id: 7\r\ndata: one\r", "\ndata: two\r\n\r\n"];
$result = iterator_to_array($stream->events($chunks));
var_dump($result);
```

Feed UTF-8 bytes from one HTTP connection per events call. Iterate the generator to consume data. The last ID and retry hint (up to nine digits in milliseconds) persist across calls. Incomplete final events are discarded. The default event limit is 1 MiB excluding line endings. Transport and reconnection belong to your app.

Run `php vendor/surfacephp/event-stream/tests/api.php` to check the example and error cases.
