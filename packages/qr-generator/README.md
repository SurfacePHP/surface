# surfacephp/qr-generator

Generate standard QR Code Model 2 symbols in a SurfacePHP app. Install through
a Composer path repository. Requires PHP 8.4+ and the SurfacePHP SDK. Encoding
is local and uses no graphics extension, native plugin or QR library.

```php
use Surface\QrGenerator\QrGenerator;

$svg = QrGenerator::svg('https://example.org/помощь', level: 'Q', scale: 6);
$rows = QrGenerator::matrix('Привет 👋');
$raw = QrGenerator::matrix("\x00\xff\x80", level: 'L', binary: true);
```

- `matrix(string $data, string $level = 'M', bool $binary = false): array`
  returns a square list of boolean rows, 21–177 modules per side. Index as
  `$rows[$y][$x]` from the top left; `true` is dark. When drawing it, leave
  at least four white modules on every side and use square pixels.
- `svg(string $data, string $level = 'M', int $scale = 8, bool $binary = false): string`
  includes the four-module quiet zone and an opaque white background. `scale`
  sets pixels per module (1–64). Only geometry goes into the SVG.

## Encoding and limits

The encoder selects the smallest fitting version (1–40), computes Reed–Solomon
parity and scores all eight masks. It uses one byte segment, with UTF-8 ECI 26
for non-ASCII text. Binary mode preserves arbitrary bytes without ECI. Use a
decoder that supports ECI for text, or read raw byte segments for binary data;
some scanners guess a character set or stop at a NUL.

| Correction level | ASCII or binary, bytes | Non-ASCII UTF-8, bytes |
| --- | ---: | ---: |
| L | 2953 | 2952 |
| M (default) | 2331 | 2330 |
| Q | 1663 | 1662 |
| H | 1273 | 1272 |

Limits are for one version 40 symbol and count bytes, including any NULs.
Oversized payloads throw `LengthException`. Empty input, invalid UTF-8 in text
mode, unknown levels and invalid scales throw `InvalidArgumentException`.
No numeric, alphanumeric or Kanji compression, structured append, GS1 or Micro QR.

## Verification

From the repository root, `php packages/qr-generator/tests/api.php` checks
known byte streams, format information, parity, interleaving, size boundaries,
invalid arguments and SVG rendering without an external decoder.

For an independent scan, `php packages/qr-generator/tests/pgm.php [L|M|Q|H] [text|binary]`
reads stdin verbatim and writes an 8-pixel-per-module P5 grayscale image to
stdout. Defaults: `M text`. For example, with ZBar available in CI:

```sh
printf '%s' 'SurfacePHP QR 42' | php packages/qr-generator/tests/pgm.php Q > qr.pgm
zbarimg --quiet --raw qr.pgm
```

Expected text: `SurfacePHP QR 42`. For binary verification, compare the
decoder's raw segment bytes with stdin before any character conversion.
