<?php

declare(strict_types=1);

use Surface\Geo\Geo;

require dirname(__DIR__, 3) . '/tests/support.php';
require dirname(__DIR__) . '/src/Geo.php';

$points = [[38.5, -120.2], [40.7, -120.95], [43.252, -126.453]];
$line = '_p~iF~ps|U_ulLnnqC_mqNvxq`@';
ensure(Geo::decode($line) === $points && Geo::encode($points) === $line, 'Polyline reference vector');
$extremes = [[-90.0, 180.0], [90.0, -180.0], [0.123456, -0.000001]];
ensure(Geo::decode(Geo::encode($extremes, 6), 6) === $extremes, 'Six decimal places');
ensure(abs(Geo::distance([0, 179], [0, -179]) - 222390.16) < 0.1, 'Antimeridian');
ensure(Geo::bearing([0, 0], [0, -1]) === 270.0 && Geo::bearing([0, 0], [0, 180]) === null, 'Bearing');
ensure(Geo::distance([1, 2], [1, 2]) === 0.0 && Geo::bearing([1, 2], [1, 2]) === null, 'Coincident');
foreach (['?', '_____', '______??', '_??', 'x!', '~~~~~^?', "\x7f?"] as $input) {
    try {
        Geo::decode($input);
        throw new RuntimeException("Malformed route accepted: $input");
    } catch (InvalidArgumentException) {
    }
}
foreach ([[91, 0], [0, -181], [NAN, 0], [0, INF], [1], ['1', 2]] as $point) {
    try {
        Geo::encode([$point]);
        throw new RuntimeException('Invalid point accepted');
    } catch (InvalidArgumentException) {
    }
}
echo "Geo: polyline 5/6, antimeridian, degenerate bearings and rejected inputs passed\n";
