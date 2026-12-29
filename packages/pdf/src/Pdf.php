<?php

declare(strict_types=1);

namespace Surface\Pdf;

use InvalidArgumentException;
use LengthException;

final class Pdf
{
    /** Return a deterministic A4 document with 12 pt text, 50 lines per page. */
    public static function text(string $text, ?string $trueType = null): string
    {
        if (strlen($text) > 1048576) {
            throw new LengthException('Text exceeds 1 MiB.');
        }
        if (!preg_match('//u', $text) || preg_match('/[\x00-\x08\x0b\x0e-\x1f\x7f]/', $text)) {
            throw new InvalidArgumentException('Expected UTF-8 text.');
        }
        $font = $trueType === null ? null : new TrueType($trueType);
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '', 3 => ''];
        $pages = $ids = $widths = $unicode = [];
        $glyphMap = "\0\0";
        $lines = [];
        $flush = static function () use (&$pages, &$lines, &$objects): void {
            if (count($pages) >= 512) {
                throw new LengthException('Document exceeds 512 pages.');
            }
            $id = count($objects) + 1;
            $pages[] = "$id 0 R";
            $objects[$id] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '
                . '/Resources << /Font << /F1 3 0 R >> >> /Contents ' . ($id + 1) . ' 0 R >>';
            $body = "BT\n/F1 12 Tf\n15 TL\n42 790 Td\n";
            foreach ($lines as $line) {
                $body .= '<' . bin2hex($line) . "> Tj\nT*\n";
            }
            $objects[$id + 1] = self::stream($body . 'ET');
            $lines = [];
        };
        $line = '';
        $width = 0;
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $text);
        for ($i = 0; $i < strlen($text); ++$i) {
            $code = ord($text[$i]);
            if ($code === 10 || $code === 12) {
                $lines[] = $line;
                $line = '';
                $width = 0;
                if ($code === 12 || count($lines) === 50) {
                    $flush();
                }
                continue;
            }
            if ($code >= 128) {
                if (!$font || $code >= 240) {
                    throw new InvalidArgumentException('Non-ASCII text requires a BMP TrueType font and BMP characters.');
                }
                $code = $code < 224 ? ($code & 31)
                    : (($code & 15) << 6) | (ord($text[++$i]) & 63);
                $code = ($code << 6) | (ord($text[++$i]) & 63);
            }
            if ($font && !isset($ids[$code])) {
                [$glyph, $advance] = $font->glyph($code);
                $id = count($ids) + 1;
                $ids[$code] = $id;
                $widths[$id] = $advance;
                $unicode[] = sprintf('<%04X> <%04X>', $id, $code);
                $glyphMap .= pack('n', $glyph);
            }
            $advance = $font ? $widths[$ids[$code]] : 600;
            if ($width + $advance > 42500) {
                $lines[] = $line;
                if (count($lines) === 50) {
                    $flush();
                }
                $line = '';
                $width = 0;
            }
            $line .= $font ? pack('n', $ids[$code]) : chr($code);
            $width += $advance;
        }
        if ($line !== '' || $lines || !$pages) {
            $lines[] = $line;
            $flush();
        }
        $objects[2] = '<< /Type /Pages /Count ' . count($pages) . ' /Kids [' . implode(' ', $pages) . '] >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>';
        if ($font && $ids) {
            $ref = count($objects) + 1;
            $objects[3] = "<< /Type /Font /Subtype /Type0 /BaseFont /SurfaceText /Encoding /Identity-H "
                . "/DescendantFonts [$ref 0 R] /ToUnicode " . ($ref + 4) . ' 0 R >>';
            $objects[] = '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /SurfaceText '
                . '/CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> '
                . '/W [1 [' . implode(' ', $widths) . ']] /FontDescriptor ' . ($ref + 1)
                . ' 0 R /CIDToGIDMap ' . ($ref + 3) . ' 0 R >>';
            $objects[] = '<< /Type /FontDescriptor /FontName /SurfaceText /Flags 4 ' . $font->descriptor()
                . ' /FontFile2 ' . ($ref + 2) . ' 0 R >>';
            $objects[] = self::stream($font->bytes, '/Length1 ' . strlen($font->bytes));
            $objects[] = self::stream($glyphMap);
            $map = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
                . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
                . "/CMapName /SurfaceText-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
            foreach (array_chunk($unicode, 100) as $chunk) {
                $map .= count($chunk) . " beginbfchar\n" . implode("\n", $chunk) . "\nendbfchar\n";
            }
            $objects[] = self::stream($map . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend");
        }
        $pdf = "%PDF-1.7\n%\xe2\xe3\xcf\xd3\n";
        $size = count($objects) + 1;
        $xref = "xref\n0 $size\n0000000000 65535 f \n";
        foreach ($objects as $id => $body) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "$id 0 obj\n$body\nendobj\n";
        }
        return $pdf . $xref . "trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
    }

    private static function stream(string $data, string $extra = ''): string
    {
        return '<< /Length ' . strlen($data) . " $extra >>\nstream\n$data\nendstream";
    }
}
