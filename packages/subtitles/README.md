# Subtitles

Generate WebVTT and SubRip caption tracks. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add subtitles
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\Subtitles\Subtitles;

require __DIR__ . '/vendor/autoload.php';

$cues = [[1250, 2500, 'Hello & welcome']];
$result = Subtitles::export($cues);
var_dump($result);
```

Pass ordered [startMs, endMs, plainText] triples. Overlaps are allowed. Blank cue lines are rejected. Both formats escape markup; SubRip rendering of entities depends on the player.

Run `php vendor/surfacephp/subtitles/tests/api.php` to check the example and error cases.
