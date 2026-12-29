# surfacephp/pdf

Install `surfacephp/pdf` from the candidate Composer catalog. Requires PHP 8.4+
and SurfacePHP. No external renderer or additional PHP extension is required.

```php
use Surface\Pdf\Pdf;

$font = file_get_contents(__DIR__ . '/assets/Report-Regular.ttf');
$bytes = Pdf::text("Отчёт\nИтого: 1250 ₽\fPage 2", $font);
file_put_contents($outputPath, $bytes);
```

`Pdf::text("Receipt\nTotal: 12.50")` uses Courier for printable ASCII. A supplied
font is embedded in full. Use a trusted static TrueType font licensed for
embedding with a Unicode format 4 cmap. The caller supplies the font. Unsupported
glyphs and characters outside the Unicode BMP are rejected; no shaping, bidi
layout, emoji fallback or font subsetting. Layout uses 12 pt text on A4,
character wrapping, 50 lines per page and form feeds for page breaks.

The document is built in memory. Limits: 1 MiB of input text, 16 MiB of font
data, 512 pages. Invalid inputs raise `InvalidArgumentException`, excessive
document sizes raise `LengthException`. Save to an app-writable path.

Run `php packages/pdf/tests/api.php` in the SDK checkout. On Linux, pass a
TrueType font supporting Cyrillic and Greek to also check the document with
qpdf and Poppler.
