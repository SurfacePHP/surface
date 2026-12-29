# surfacephp/csv

Install `surfacephp/csv` from the candidate Composer catalog. PHP 8.4+ and
SurfacePHP. Works offline without additional extensions.

```php
use Surface\Csv\Csv;

$csv = new Csv(separator: ';', maxBytes: 1048576, maxColumns: 20);
$bytes = $csv->encode([['id', 'city'], ['001', '東京']]);
foreach ($csv->rows($bytes) as $fields) {
    echo implode(' | ', $fields), "\n";
}
```

The input is a UTF-8 string with optional BOM. The iterator yields one row at a
time. Separators: comma, semicolon, tab or pipe. Fields stay strings; blank
lines produce one empty field. Doubled quotes and quoted newlines round-trip.
Export quotes every field and writes CRLF. The default limit is 8 MiB per
document and 1024 fields per row. Expect `InvalidArgumentException` for
malformed input and `LengthException` when a limit is exceeded.

Use `encode($rows, spreadsheet: true)` for spreadsheet exports: this prefixes
common formula-like strings with an apostrophe, changing their literal value.
Spreadsheet import rules vary; import untrusted columns as text and disable
formula interpretation. Use the default mode for lossless data exchange.

Run `php packages/csv/tests/api.php` from the SDK checkout.
