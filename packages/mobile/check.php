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
    ensure(property_exists($report, 'info') && property_exists($report, 'directory')
        && ($report->info === null || is_bool($report->info->development))
        && ($report->directory === null || str_starts_with($report->directory, '/')), 'Invalid App Info result');
    $battery = $report->battery;
    if ($os === 'android') {
        ensure(is_object($battery) && $battery->percent === ($pass === 1 ? 37 : 84)
            && $battery->charging === ($pass === 2), 'Wrong simulated battery state');
    } elseif ($battery !== 'unavailable') {
        ensure(is_int($battery->percent) && $battery->percent >= 0 && $battery->percent <= 100
            && (is_bool($battery->charging) || $battery->charging === null), 'Invalid iOS battery');
    }
    if ($pass === 2) {
        ensure($report->urlError === null && is_bool($report->opened), 'URL dispatch failed');
    }
}

if (realpath($argv[0]) === __FILE__) {
    $report = readJson($argv[3]);
    echo json_encode($report, JSON_THROW_ON_ERROR), "\n";
    verifyMobile($report, $argv[1], (int) $argv[2]);
    echo "PASS $argv[1] phase $argv[2]: storage, QR, native callbacks and extension inventory\n";
}
