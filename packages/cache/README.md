# surfacephp/cache

Cache small, disposable byte strings in `Surface\Storage`. Install from a
Composer path repository. Requires PHP 8.4+ and `surfacephp/surface` (1.0.0-rc.2
through 1.x). No native build or additional packages are needed.

```php
use Surface\Cache\Cache;

$cache = new Cache('org.example.reader', quotaBytes: 1_048_576);
$cache->set('article/42', 'Saved text', ttl: 300);
echo $cache->get('article/42', 'Unavailable');
$cache->remove('article/42');
```

- Keys are case-sensitive, nonblank UTF-8 strings of 1–256 bytes without ASCII
  control characters. Values may contain arbitrary bytes, including an empty string.
- `ttl` is a positive number of seconds. Omit it for no expiration. At the
  expiration timestamp, `has()` returns false and `get()` returns the supplied
  default or null. Successful writes discard expired entries. For tests, pass
  `clock:` a callable returning nonnegative integer Unix seconds.
- `set()` enforces the per-app file quota (default 1 MiB), including JSON,
  key hashes and Base64 encoding. Oldest writes are evicted first. Replacing
  a key refreshes its position; reading it leaves the order unchanged. An entry
  that cannot fit alone raises `LengthException` and leaves the file intact.
- `remove()` returns true when it removes a live key. `clear()` deletes only
  this app's cache file and returns false if absent. Storage errors and malformed
  data raise exceptions; `clear()` can discard a corrupt file.

## Limits

The cache reads the entire file and replaces it atomically on updates. Allow
space for a temporary copy. Use one writer per app: concurrent updates can
overwrite each other. The file name uses a hash of the validated app ID, and
keys never become paths. Distinct IDs have separate files even in a shared
`SURFACE_DATA_DIR`. Keep the directory private; hashing provides no access
control or encryption. Keep secrets in secure storage.

Run `php packages/cache/tests/api.php` from the SDK root after `composer install`.
