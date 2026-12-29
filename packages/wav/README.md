# WAV

Read and write canonical PCM16 WAV buffers. Requires PHP 8.4+ and SurfacePHP. Install from the RC.5 offline catalog:

```sh
surface plugin add wav
```

Save as `example.php` in the project and run `php example.php`:

```php
<?php

use Surface\Wav\Wav;

require __DIR__ . '/vendor/autoload.php';

$bytes = Wav::encode(pack('v*', 0, 100, 0, 0), 44100, 2);
$result = Wav::decode($bytes);
var_dump($result);
```

Use interleaved signed little-endian 16-bit samples, mono or stereo at up to 384000 Hz. Decode accepts canonical 44-byte headers only. No codecs, playback or recording. Use short buffers to bound memory.

Run `php vendor/surfacephp/wav/tests/api.php` to check the example and error cases.
