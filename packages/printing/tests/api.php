<?php

declare(strict_types=1);

use Surface\Printing\Printing;

require dirname(__DIR__, 2) . '/native-test.php';
require dirname(__DIR__) . '/src/Printing.php';
require dirname(__DIR__, 2) . '/pdf/src/Pdf.php';

$pdf = Surface\Pdf\Pdf::text("Test\fPage two");
probe('printing', 'available', [], Printing::available(...), false);
$args = ['pdf' => base64_encode($pdf), 'title' => 'Отчёт'];
$print = fn() => Printing::pdf($pdf, 'Отчёт');
probe('printing', 'pdf', $args, $print, null, 'unavailable');
probe('printing', 'pdf', $args, $print, 'cancelled');
probe('printing', 'pdf', $args, $print, 'submitted');
invalidInput(fn() => Printing::pdf('bad'));
invalidInput(fn() => Printing::pdf('%PDF-1.7'));
invalidInput(fn() => Printing::pdf($pdf, ' '));
invalidInput(fn() => Printing::pdf($pdf, "job\nname"));
echo "Printing: PDF bytes, simulated cancellation, submission and retry passed\n";
