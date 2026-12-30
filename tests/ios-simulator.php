<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';

function iosRuntime(array $names, string $sdk): string
{
    ensure((bool) preg_match('/^\d+\.\d+(?:\.\d+)?$/D', $sdk), 'Invalid simulator SDK');
    [$major, $minor] = array_map('intval', explode('.', $sdk));
    $choices = [];
    foreach ($names as $name) {
        if (preg_match('/^com\.apple\.CoreSimulator\.SimRuntime\.iOS-(\d+)-(\d+)(?:-(\d+))?$/D', $name, $m)) {
            $a = (int) $m[1];
            $b = (int) $m[2];
            if ($a >= 17 && $a <= $major) {
                $choices[$name] = [$a, $a === $major ? -abs($minor - $b) : $b, $b, (int) ($m[3] ?? 0)];
            }
        }
    }
    ensure($choices !== [], "Install a compatible iOS 17+ simulator for SDK $sdk");
    arsort($choices);
    return array_key_first($choices);
}

function simulatorFixture(string $device, string $bundle): void
{
    ensure(
        preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $device)
        && in_array(
            $bundle,
            [
                'dev.surfacephp.probes',
                'dev.surfacephp.go',
                'dev.surfacephp.smoke',
                'dev.surfacephp.webprobe',
                'dev.surfacephp.mediachecks',
            ],
            true,
        ),
        'Expected a specific simulator and test bundle',
    );
}

function simulatorDiagnostics(string $device, string $bundle, ?callable $run = null): array
{
    $run ??= testProcess(...);
    simulatorFixture($device, $bundle);
    $predicate =
        '(process == "SpringBoard" OR process == "runningboardd" OR process == "CoreSimulatorBridge" '
        . 'OR process == "launchd_sim") AND eventMessage CONTAINS "'
        . $bundle
        . '"';
    try {
        [$code, $log] = $run(
            [
                'xcrun',
                'simctl',
                'spawn',
                $device,
                'log',
                'show',
                '--last',
                '2m',
                '--info',
                '--style',
                'compact',
                '--predicate',
                $predicate,
            ],
            40,
            check: false,
        );
    } catch (Throwable) {
        return ['available' => false];
    }
    $markers = [
        'denied',
        'not found',
        'not registered',
        'invalid code signature',
        'entitlement',
        'security',
        'launch failed',
        'launch-failed',
        'job spawn failed',
        'unavailable',
        'wrong architecture',
        'exited',
        'watchdog',
        'timed out',
        'locked',
        'not booted',
        'not ready',
    ];
    preg_match_all('/\b[A-Za-z]{2,40}(?:ErrorDomain|ProcessExit)[: ,=]+\d{1,5}\b/', $log, $errors);
    $errors = array_unique($errors[0]);
    sort($errors);
    return [
        'available' => $code === 0,
        'categories' => array_values(array_filter($markers, fn($marker) => stripos($log, $marker) !== false)),
        'errors' => array_slice($errors, 0, 16),
    ];
}

function iosLaunch(
    string $device,
    string $bundle,
    array $args = [],
    array &$attempts = [],
    ?callable $run = null,
    ?callable $wait = null,
): int {
    $run ??= testProcess(...);
    $wait ??= sleep(...);
    simulatorFixture($device, $bundle);
    // A timeout is ambiguous. Only an explicit SpringBoard refusal is safe to retry.
    foreach ([2, 4, 8, 16, 0] as $delay) {
        [$code, $out, $err] = $run(['xcrun', 'simctl', 'launch', $device, $bundle, ...$args], 300, check: false);
        if ($code === 0) {
            ensure(
                (bool) preg_match('/^' . preg_quote($bundle, '/') . ': ([1-9]\d*)$/D', trim($out), $match),
                'Unexpected launch response',
            );
            $attempts[] = ['exit' => 0, 'pid' => (int) $match[1]];
            return (int) $match[1];
        }
        $denied =
            $code === 1
            && trim($out) === ''
            && str_contains($err, 'The request was denied by service delegate (SBMainWorkspace)')
            && str_contains($err, '(domain=FBSOpenApplicationServiceErrorDomain, code=1)');
        $attempts[] = ['exit' => $code, 'denied' => $denied];
        ensure($denied && $delay > 0, "Launch failed: $code");
        fwrite(STDERR, "Simulator denied launch of $bundle; retry in {$delay}s\n");
        $wait($delay);
    }
    throw new RuntimeException('Simulator launch failed');
}

if (realpath($argv[0]) === __FILE__) {
    if ($argv[1] === 'runtime') {
        $sdk = trim(testProcess(['xcrun', '--sdk', 'iphonesimulator', '--show-sdk-version'], 45)[1]);
        echo iosRuntime(array_slice($argv, 2), $sdk), "\n";
    } else {
        ensure($argv[1] === 'launch' && $argc === 4, 'Expected launch DEVICE BUNDLE');
        try {
            echo iosLaunch($argv[2], $argv[3]), "\n";
        } catch (RuntimeException $error) {
            fwrite(STDERR, 'Simulator diagnostics: ' . json_encode(simulatorDiagnostics($argv[2], $argv[3])) . "\n");
            throw $error;
        }
    }
}
