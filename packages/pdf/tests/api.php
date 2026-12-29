<?php

declare(strict_types=1);

use Surface\Pdf\Pdf;

require dirname(__DIR__, 3) . '/tests/support.php';
require dirname(__DIR__) . '/src/TrueType.php';
require dirname(__DIR__) . '/src/Pdf.php';

$input = "Text (1) \\ endstream\n" . str_repeat("item\r\n", 50) . "\fLast";
$pdf = Pdf::text($input);
ensure($pdf === Pdf::text($input) && str_starts_with($pdf, '%PDF-1.7') && str_contains($pdf, '/Count 3 '), 'Pagination');
ensure(!str_contains($pdf, 'Text (1)') && str_contains($pdf, bin2hex('Text (1) \\ endstream')), 'Unsafe text');
ensure(preg_match('/startxref\n(\d+)\n%%EOF\n\z/', $pdf, $match) === 1, 'No trailer');
$xref = explode("\n", substr($pdf, (int) $match[1]));
ensure($xref[0] === 'xref' && $xref[1] === '0 10', 'Wrong cross-reference table');
for ($id = 1; $id < 10; ++$id) {
    ensure(str_starts_with(substr($pdf, (int) $xref[$id + 2]), "$id 0 obj\n"), "Wrong object $id");
}
ensure(str_contains(Pdf::text(str_repeat('W', 71)), "T*\n<57>"), 'Line wrapping');
foreach ([["\xff"], ['字'], ["\0"], ['text', "\0\1\0\0"], [str_repeat("\f", 513)], [str_repeat('a', 1048577)]] as $args) {
    try {
        Pdf::text(...$args);
        throw new RuntimeException('Invalid PDF input accepted');
    } catch (InvalidArgumentException|LengthException) {
    }
}
if (isset($argv[1])) {
    $font = file_get_contents($argv[1]);
    $file = workspace('pdf') . '/Report Ω.pdf';
    $input = "Привет, мир!\nΑθήνα\fSurface (2026)";
    $document = Pdf::text($input, $font);
    ensure(str_contains($document, $font) && $document === Pdf::text($input, $font), 'Font embedding');
    ensure(file_put_contents($file, $document) === strlen($document), 'Cannot save PDF');
    output(['qpdf', '--check', $file]);
    ensure(preg_match('/^Pages:\s+2$/m', output(['pdfinfo', $file])) === 1, 'Wrong page count');
    $read = output(['pdftotext', '-enc', 'UTF-8', $file, '-']);
    ensure(preg_replace('/\s+/u', '', $read) === preg_replace('/\s+/u', '', $input), 'Wrong Unicode text');
    output(['pdftoppm', '-singlefile', '-gray', '-r', '36', $file, "$file-render"]);
    $pixels = file_get_contents("$file-render.pgm");
    ensure(substr_count($pixels, "\xff") < strlen($pixels) - 120, 'Blank rendered page');
    echo "PDF: embedded font, qpdf, page count, Cyrillic/Greek extraction and rendering passed\n";
}
echo "PDF: pagination, wrapping, limits, deterministic output and xref passed\n";
