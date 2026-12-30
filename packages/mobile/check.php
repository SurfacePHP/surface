<?php

declare(strict_types=1);

require_once __DIR__ . '/../../scripts/cli.php';

// This is deliberately specific to the 1x1 opaque green crop of a red/green row.
// A single pixel has no neighbours, so every PNG filter has a zero predictor.
function verifyGreenPixel(mixed $encoded): void
{
    ensure(is_string($encoded) && strlen($encoded) < 8192, 'Missing cropped image');
    $png = base64_decode($encoded, true);
    ensure(is_string($png) && str_starts_with($png, "\x89PNG\r\n\x1a\n"), 'Invalid crop encoding');
    $data = $palette = '';
    $color = $depth = null;
    for ($i = 8; $i + 12 <= strlen($png); $i += $size + 12) {
        $size = unpack('N', $png, $i)[1];
        ensure($size <= strlen($png) - $i - 12, 'Invalid PNG length');
        $type = substr($png, $i + 4, 4);
        $chunk = substr($png, $i + 8, $size);
        ensure(pack('N', crc32($type . $chunk)) === substr($png, $i + 8 + $size, 4), 'PNG checksum');
        if ($type === 'IHDR') {
            ensure($i === 8 && $size === 13 && substr($chunk, 0, 8) === pack('NN', 1, 1), 'Wrong dimensions');
            $depth = ord($chunk[8]);
            $color = ord($chunk[9]);
        } elseif ($type === 'PLTE') {
            $palette = $chunk;
        } elseif ($type === 'IDAT') {
            $data .= $chunk;
        } elseif ($type === 'IEND') {
            ensure($size === 0 && $i + 12 === strlen($png), 'Trailing PNG data');
            break;
        }
    }
    ensure(($type ?? '') === 'IEND' && $data !== '', 'Incomplete PNG');
    $row = gzuncompress($data, 32);
    ensure(is_string($row) && strlen($row) >= 2 && ord($row[0]) <= 4, 'Invalid pixel');
    if ($color === 3 && in_array($depth, [1, 2, 4, 8], true)) {
        $rgb = substr($palette, 3 * (ord($row[1]) >> (8 - $depth)), 3);
    } else {
        ensure($depth === 8 && in_array($color, [2, 6], true), 'Unexpected crop format');
        $rgb = substr($row, 1, 3);
    }
    ensure($rgb === "\0\xff\0", 'Expected the green pixel');
}

function verifyMobile(object $report, string $os, int $pass): void
{
    ensure(in_array($os, ['ios', 'android'], true) && in_array($pass, [1, 2], true), 'Wrong target or phase');
    ensure(!isset($report->error), $report->error ?? 'Mobile failure');
    $portable = require __DIR__ . '/../portable.php';
    ensure(count($portable) === 31 && ($report->portable ?? null) === array_keys($portable), 'Missing portable API results');
    ensure(($report->audio->state ?? null) === 'idle' && ($report->audio->granted ?? null) === false
        && ($report->pauseError ?? null) === 'invalid-state' && ($report->resumeError ?? null) === 'invalid-state'
        && ($report->stopError ?? null) === 'invalid-state' && ($report->startError ?? null) === 'denied'
        && ($report->cancelAudio ?? null) === false, 'Unexpected microphone access or idle transition');
    ensure(($report->invalidInputs ?? null) === ['web', 'email', 'phone', 'sms', 'print', 'search', 'reverse', 'timeout'],
        'Missing input rejection');
    ensure(is_bool($report->geocoder ?? null) && ($report->cancelGeo ?? null) === false
        && is_bool($report->printing ?? null) && ($report->review ?? null) === ($os === 'ios' ? 'storekit' : 'google-play'),
        'Wrong service capabilities');
    verifyGreenPixel($report->crop ?? null);
    ensure(is_bool($report->sensors->accelerometer ?? null) && is_bool($report->sensors->gyroscope ?? null)
        && ($report->cancelSensors ?? null) === false,
        'Missing sensor inventory');
    $kind = $pass === 1 ? 'accelerometer' : 'gyroscope';
    if ($report->sensors->$kind) {
        foreach (['x', 'y', 'z'] as $axis) {
            $number = $report->sample->$axis ?? null;
            ensure((is_float($number) || is_int($number)) && is_finite($number), 'Invalid sensor sample');
        }
    } else {
        ensure(($report->sample ?? null) === 'unavailable', 'Unexpected sensor sample');
    }
    ensure($report->pass === $pass && $report->storage === ($pass === 1 ? 'written' : 'restored and removed')
        && ($report->cacheCleared ?? null) === ($pass === 2) && ($report->grid ?? null) === 29
        && $report->qr === 'e693a48844d9142afeb65e8173b405f1d4574f52648be0f51c009b018873ad8c',
        'Wrong lifecycle or QR output');
    ensure(($report->zip ?? null) === true && ($report->openssl ?? null) === true
        && ($report->archive ?? null) === hash('sha256', str_repeat("ZIP $pass\0東京\n", 512))
        && ($report->websocket ?? null) === "echo:mobile-$pass" && ($report->untrusted ?? null) === true,
        'Missing ZIP round trip, WSS echo or untrusted certificate rejection');
    ensure(($report->zipLimit ?? null) === true && ($report->timeout ?? null) === 'upgrading'
        && ($report->binary ?? null) === bin2hex("$pass\xff\0") && ($report->pong ?? null) === "ping-$pass"
        && ($report->invalidPing ?? null) === true && ($report->abort ?? null) === 'closed', 'Missing extension checks');
    ensure(($report->csv ?? null) === '24f15c5d9dadc9975e19674851929133ce68f72993d8bc4e06ff9548d09921c4'
        && ($report->pdf ?? null) === 'a6e7e00b672ac1c64a2f03b0d5b542c3a00fbecfb6d4fcdc91c92d988ee6b587'
        && ($report->route ?? null) === '_p~iF~ps|U_ulLnnqC_mqNvxq`@'
        && ($report->distanceMeters ?? null) === 222390 && ($report->west ?? null) === 270
        && ($report->paths ?? null) === 'verified data, cache and temporary', 'Wrong document, route or paths');
    $zone = $report->zone ?? null;
    ensure(($report->overlap ?? null) === [1730611800, 1730615400] && is_object($zone)
        && ($report->localTime ?? null) === '2024-01-01 05:45 +05:45'
        && in_array($zone->id ?? null, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
        && ($zone->offsetSeconds ?? null) === (new DateTimeZone($zone->id))->getOffset(new DateTimeImmutable('@1704067200')),
        'Invalid system zone or transition');
    $info = $report->info ?? null;
    ensure(is_object($info) && ($info->id ?? null) === 'dev.surfacephp.probes'
        && ($info->name ?? null) === 'Mobile Probes' && ($info->development ?? null) === true
        && ($info->version ?? null) === ($os === 'android' ? '2.3.1' : '1.0')
        && ($info->build ?? null) === ($os === 'android' ? 71 : 1)
        && ($report->display ?? null) === 'Mobile Probes'
        && ($report->label ?? null) === ($os === 'android' ? '2.3.1 (71)' : '1.0 (1)'), 'Wrong application metadata');
    ensure(is_string($report->directory ?? null) && str_starts_with($report->directory, '/')
        && strlen($report->directory) > 1, 'Missing application directory');
    $battery = $report->battery;
    if ($os === 'android') {
        ensure(is_object($battery) && $battery->percent === ($pass === 1 ? 37 : 84)
            && $battery->charging === ($pass === 2), 'Wrong simulated battery state');
    } elseif ($battery !== 'unavailable') {
        ensure(is_int($battery->percent) && $battery->percent >= 0 && $battery->percent <= 100
            && (is_bool($battery->charging) || $battery->charging === null), 'Invalid iOS battery');
    }
    if ($pass === 2) {
        ensure(property_exists($report, 'urlError') && $report->urlError === null && $report->opened === true,
            'The system did not accept the URL');
    }
}

if (realpath($argv[0]) === __FILE__) {
    $report = readJson($argv[3]);
    echo json_encode($report, JSON_THROW_ON_ERROR), "\n";
    verifyMobile($report, $argv[1], (int) $argv[2]);
    echo "PASS $argv[1] phase $argv[2]: storage, QR, native callbacks and extension inventory\n";
}
