# surfacephp/preferences

Store small non-secret settings in the application's private Surface storage.
Install from a Composer path repository. This PHP package needs no native build.

```php
use Surface\Preferences\Preferences;

$settings = new Preferences('org.example.reader', 'reader-1');
$settings->set('theme', 'dark');
echo $settings->get('theme', 'system');
$settings->remove('theme');
```

Keys and profiles are case-sensitive UTF-8 names (1–256 bytes). Supply booleans,
integers, finite floats, strings or lists of strings. A missing key returns
the supplied default or null. Invalid JSON and storage errors propagate.
Each key is replaced atomically; there is no transaction across keys. When the
host sets `SURFACE_DATA_DIR`, it must provide a separate directory per app.
Use secure storage for secrets.

Run `php packages/preferences/tests/api.php` from an SDK checkout after Composer install.
