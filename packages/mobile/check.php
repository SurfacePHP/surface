<?php

declare(strict_types=1);

require_once __DIR__ . '/../../scripts/cli.php';

function verifyMobile(object $report, string $os, int $pass): void
{
    ensure(in_array($os, ['ios', 'android'], true) && in_array($pass, [1, 2], true), 'Wrong target or phase');
    ensure(!isset($report->error), $report->error ?? 'Mobile failure');
    ensure($report->pass === $pass && $report->storage === ($pass === 1 ? 'written' : 'restored and removed')
        && $report->qr === 'e693a48844d9142afeb65e8173b405f1d4574f52648be0f51c009b018873ad8c',
        'Wrong lifecycle or QR output');
    ensure(is_bool($report->zip) && is_bool($report->openssl), 'Missing PHP extension inventory');
    ensure(($report->csv ?? null) === '24f15c5d9dadc9975e19674851929133ce68f72993d8bc4e06ff9548d09921c4'
        && ($report->pdf ?? null) === 'a6e7e00b672ac1c64a2f03b0d5b542c3a00fbecfb6d4fcdc91c92d988ee6b587'
        && ($report->route ?? null) === '_p~iF~ps|U_ulLnnqC_mqNvxq`@'
        && ($report->paths ?? null) === 'verified data, cache and temporary', 'Wrong document, route or paths');
    $zone = $report->zone ?? null;
    ensure(($report->overlap ?? null) === [1730611800, 1730615400] && is_object($zone)
        && in_array($zone->id ?? null, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
        && ($zone->offsetSeconds ?? null) === (new DateTimeZone($zone->id))->getOffset(new DateTimeImmutable('@1704067200')),
        'Invalid system zone or transition');
    $info = $report->info ?? null;
    ensure(is_object($info) && ($info->id ?? null) === 'dev.surfacephp.probes'
        && ($info->name ?? null) === 'Mobile Probes' && ($info->development ?? null) === true
        && ($info->version ?? null) === ($os === 'android' ? '2.3.1' : '1.0')
        && ($info->build ?? null) === ($os === 'android' ? 71 : 1), 'Wrong application metadata');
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
