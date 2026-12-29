<?php

declare(strict_types=1);

use Surface\AppInfo\AppInfo;
use Surface\NshCallbacks;

require dirname(__DIR__, 3) . '/autoload.php';
require dirname(__DIR__, 3) . '/tests/support.php';
require dirname(__DIR__) . '/src/AppInfo.php';

$results = [];
$onInfo = static function (?AppInfo $info, ?string $error) use (&$results): void {
    $results[] = [$info, $error];
};
$onPath = static function (?string $path, ?string $error) use (&$results): void {
    $results[] = [$path, $error];
};

$infoId = AppInfo::current($onInfo);
$pathId = AppInfo::dataDirectory($onPath);
ensure($infoId !== $pathId && $results === [], 'Expected two asynchronous requests');
ensure(NshCallbacks::calls() === [
    ['id' => $infoId, 'method' => 'App.info', 'arguments' => []],
    ['id' => $pathId, 'method' => 'App.dataDirectory', 'arguments' => []],
], 'Wrong NSH calls');
NshCallbacks::commitSnapshot();

$path = 'C:\\Users\\Reader\\App Data\\Книги';
$metadata = [
    'id' => 'org.example.reader',
    'name' => 'Книги',
    'version' => '1.2.0-rc.1',
    'build' => 0,
    'development' => false,
];
NshCallbacks::complete(['id' => $pathId, 'ok' => true, 'value' => $path]);
NshCallbacks::complete(['id' => $infoId, 'ok' => true, 'value' => $metadata]);
ensure(count($results) === 2 && $results[0] === [$path, null], 'Lost out-of-order completion');
[$app, $error] = $results[1];
ensure($error === null && $app instanceof AppInfo && get_object_vars($app) === $metadata, 'Changed metadata');
ensure($app->displayName() === 'Книги' && $app->versionLabel() === '1.2.0-rc.1 (0)', 'Lost zero build');

foreach ([
    [['id' => 'org.example.reader', 'name' => ' ', 'build' => 42], 'org.example.reader', 'Build 42'],
    [['version' => '0', 'build' => null], null, '0'],
    [['id' => null, 'name' => null, 'version' => null, 'build' => null], null, null],
] as [$fields, $name, $label]) {
    $id = AppInfo::current($onInfo);
    $value = (object) ($fields + ['development' => true]);
    NshCallbacks::complete(['id' => $id, 'ok' => true, 'value' => $value]);
    [$app, $error] = array_pop($results);
    ensure($error === null && $app?->development === true, 'Expected a development build');
    ensure($app->displayName() === $name && $app->versionLabel() === $label, 'Incorrect fallback');
}
NshCallbacks::commitSnapshot();

foreach ([
    ['current', $onInfo, 'App.info', $metadata, [
        false, [], ['id' => 'demo'], ['development' => 0], ['name' => 7] + $metadata,
        ['id' => "a\0b"] + $metadata, ['version' => 2] + $metadata,
        ['build' => -1] + $metadata, ['build' => '42'] + $metadata, ['build' => 1.5] + $metadata,
    ]],
    ['dataDirectory', $onPath, 'App.dataDirectory', $path, [false, [], '', '  ', "bad\0path"]],
] as [$method, $then, $service, $valid, $invalid]) {
    $results = [];
    $id = AppInfo::$method($then);
    NshCallbacks::complete(['id' => $id, 'ok' => true, 'value' => null]);
    ensure($results === [[null, null]], "$service availability");
    foreach ($invalid as $value) {
        $id = AppInfo::$method($then);
        NshCallbacks::complete(['id' => $id, 'ok' => true, 'value' => $value]);
        ensure(array_pop($results) === [null, "Invalid $service response."], "$service accepted malformed data");
    }

    $failed = AppInfo::$method($then);
    NshCallbacks::complete(['id' => $failed, 'ok' => false, 'error' => 'denied']);
    ensure(array_pop($results) === [null, 'denied'], "$service lost native error");
    NshCallbacks::commitSnapshot();
    $retry = AppInfo::$method($then);
    ensure($retry !== $failed && NshCallbacks::calls() === [
        ['id' => $retry, 'method' => $service, 'arguments' => []],
    ], "$service retry not queued");
    NshCallbacks::complete(['id' => $retry, 'ok' => true, 'value' => $valid]);
    [$result, $error] = array_pop($results);
    ensure($error === null && ($result instanceof AppInfo ? get_object_vars($result) : $result) === $valid,
        "$service retry failed");
    NshCallbacks::commitSnapshot();
}

echo "App info: dispatch, metadata, directory, unavailable values, errors and retries passed\n";
