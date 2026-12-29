# surfacephp/path-provider

Install `surfacephp/path-provider` from the candidate Composer catalog. PHP
8.4+ and SurfacePHP. Resolve application-specific directories at startup.

```php
use Surface\PathProvider\Paths;

$paths = Paths::desktop('dev.example.notes');
$scratch = Paths::scratch($paths['temporary']);
try {
    file_put_contents("$scratch/note.txt", 'draft');
} finally {
    if (is_file("$scratch/note.txt")) {
        unlink("$scratch/note.txt");
    }
    rmdir($scratch);
}
```

Desktop `data` follows Surface Storage, including `SURFACE_DATA_DIR`. The
`cache` root uses XDG_CACHE_HOME or ~/.cache on Linux, ~/Library/Caches on
macOS and LOCALAPPDATA on Windows. Temporary files live beneath the cache.
Use a unique stable app ID and trusted user environment. Missing or unwritable
cache paths raise `RuntimeException`. `scratch()` creates one exclusive
directory under a trusted existing root. Clean it up when done.

Rebuild native Android and iOS apps after installation. Stock Go does not
include this backend:

```php
Paths::mobile()->then(
    static fn(array $paths) => file_put_contents($paths['data'] . '/note.txt', 'saved'),
    static fn(Throwable $error) => error_log($error->getMessage()),
);
```

Both APIs return `data`, `cache` and `temporary`. Android uses app files,
cache and a temporary subdirectory; iOS uses the SurfacePHP application data
directory, Caches and the sandbox temporary directory. The OS may purge
temporary files or caches. Persist relative names because container paths can
change between launches.

Run `php packages/path-provider/tests/api.php` from the SDK checkout.
