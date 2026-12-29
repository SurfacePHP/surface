<?php

declare(strict_types=1);

use Surface\Csv\Csv;

require dirname(__DIR__, 3) . '/tests/support.php';
require dirname(__DIR__) . '/src/Csv.php';

foreach ([',', ';', "\t", '|'] as $delimiter) {
    $csv = new Csv($delimiter);
    $rows = [['001', 'Москва', '東京', ''], ['a"b', "x\r\ny", $delimiter, '\\'], ['']];
    $encoded = $csv->encode($rows);
    ensure(iterator_to_array($csv->rows("\xef\xbb\xbf" . $encoded)) === $rows, 'Round trip');
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, $encoded);
    rewind($stream);
    foreach ($rows as $row) {
        ensure(fgetcsv($stream, 0, $delimiter, '"', '') === $row, 'Independent CSV reader');
    }
    fclose($stream);
}
$csv = new Csv();
ensure(iterator_to_array($csv->rows("x,y\r\n\r1,")) === [['x', 'y'], [''], ['1', '']], 'Empty fields');
$guarded = $csv->encode([['=1', "  +2", '@id', '-3', "\tdata", 'text']], spreadsheet: true);
ensure(iterator_to_array($csv->rows($guarded)) === [["'=1", "'  +2", "'@id", "'-3", "'\tdata", 'text']], 'Formula prefix');
foreach (['"abc', 'abc"', '"a"b', "a\0b", "\xff", 'a,b,c', '123456789'] as $invalid) {
    try {
        iterator_to_array((new Csv(maxBytes: 8, maxColumns: 2))->rows($invalid));
        throw new RuntimeException('Accepted invalid CSV');
    } catch (InvalidArgumentException|LengthException) {
    }
}
foreach ([[[]], [[1]], [['x', 'y']], [['aa']]] as $invalid) {
    try {
        (new Csv(maxBytes: 5, maxColumns: 1))->encode($invalid);
        throw new RuntimeException('Accepted invalid export');
    } catch (InvalidArgumentException|LengthException) {
    }
}
echo "CSV: four separators, BOM, quoted fields, independent parser, formulas and limits passed\n";
