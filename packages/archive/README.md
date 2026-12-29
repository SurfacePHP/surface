# surfacephp/archive

Create, inspect and extract local ZIP files with PHP 8.4+, `ext-zip` and
SurfacePHP. Install from a Composer path repository. No native plugin build
or external archiver is needed.

Check `extension_loaded('zip')` in the **target runtime**. The stock Android
and iOS native PHP profiles in SDK 1.0.0-rc.3 omit this extension. Installing
the package with a desktop Composer executable does not add it to a mobile app.

```php
use Surface\Archive\Archive;

$zip = new Archive(maxEntries: 50, maxTotalBytes: 8 * 1024 * 1024);
$zip->create('export.zip', [
    'docs/report.txt' => 'report.txt',
    'images/logo.png' => 'logo.png',
]);
foreach ($zip->entries('export.zip') as $entry) {
    echo $entry['name'], ': ', $entry['size'], " bytes\n";
}
$zip->extract('export.zip', 'restored');
```

`create()` accepts a nonempty map of ZIP names to readable regular files.
List files explicitly; directories are inferred. `entries()` validates the
directory and returns `name`, uncompressed `size`, `directory` and integer
`crc` in ZIP order. Directory names end in `/`. Only extraction reads file
payloads and verifies their actual lengths and CRC-32. CRC detects accidental
damage; it provides no proof of origin.

## Limits and filesystem rules

- Positive constructor limits default to `maxEntries: 1024`, `maxFileBytes`:
  16 MiB, `maxTotalBytes`: 64 MiB uncompressed, and `maxArchiveBytes`: 64 MiB
  on disk. The archive size is checked before opening an input and after
  closing a staged output. libzip loads directory metadata before PHP can
  check entry counts. Allow temporary disk space and set process limits for
  untrusted uploads.
- Only unencrypted stored and deflated entries are accepted. Names must be
  relative UTF-8 paths using `/`, at most 512 bytes, 16 components and 255
  bytes per component. Empty, `.` and `..` components, Windows device names,
  reserved characters, trailing dots/spaces, ASCII case collisions, file vs.
  directory conflicts, links and special files are rejected. The filesystem
  may reject additional aliases during extraction. Permissions, timestamps
  and other archive attributes are not restored.
- Use application-controlled local paths without symlinks, `./`, `../`,
  wrappers or UNC paths. Use a physical parent path where system directories
  are symlinks. Keep inputs and parents stable and private during the call;
  PHP path checks cannot prevent concurrent replacements or detect every
  Windows junction. Keep extraction outside executable and web-served trees.
- Both outputs require a new path in an existing directory. Work is staged
  under that parent and published by rename on a filesystem supporting atomic
  rename. Exceptions trigger cleanup. Concurrent writers, process termination
  and disk failures can defeat these guarantees. Invalid input and I/O errors
  throw `InvalidArgumentException` or `RuntimeException` (including
  `UnexpectedValueException`).

Run `php packages/archive/tests/api.php` from an SDK checkout after Composer install.
