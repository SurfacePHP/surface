<?php

declare(strict_types=1);

use Surface\App;

require_once __DIR__ . '/support.php';
require_once __DIR__ . '/process.php';
require_once ROOT . '/scripts/rc-components.php';

// Check both branches of the instrumented launcher with the local Go mirrors.
// Only the transport is simulated here; the component classes are installed.
if ($argc === 1) {
    $work = workspace('component-probe');
    $project = "$work/project";
    $env = [
        'HOME' => $work,
        'PATH' => getenv('PATH'),
        'TMPDIR' => $work,
        'COMPOSER_DISABLE_NETWORK' => '1',
        'SURFACE_AUTOLOAD' => ROOT . '/autoload.php',
    ];
    testProcess([PHP_BINARY, ROOT . '/apps/surface-go/prepare.php', $project], 60, ROOT, $env);
    ensure(copy(__DIR__ . '/runtime/desktop-components/app.php', "$project/app.php"), 'Cannot stage probe');
    foreach (['ios' => 1, 'linux' => 2] as $os => $pass) {
        $out = "$work/$os";
        directory($out);
        $target = $os === 'ios'
            ? ['SURFACE_DATA_DIR' => $out]
            : ['SURFACE_TEST_OUTPUT' => $out, 'SURFACE_TEST_PASS' => (string) $pass];
        testProcess([PHP_BINARY, __FILE__, $os], 30, $project, $target + $env);
        $proof = rcComponents(readJson("$out/components.json"), $os, $pass);
        ensure(
            $proof['views'] === 11
            && $proof['injectedEvents'] === 6
            && $proof['rejections'] === 7
            && $proof['calls'] === 11,
            'Incomplete component test',
        );
    }
    echo "PASS installed NSH components: 11 views, 6 injected events, 7 rejections, 11 simulated responses per run\n";
    exit();
}

ensure($argc === 2 && in_array($argv[1], ['ios', 'linux'], true), 'Unexpected simulated platform');
require getcwd() . '/app.php';
$pass = $argv[1] === 'ios' ? 1 : 2;
$frame = App::snapshot();
$seen = [];
foreach ([
    [['code', 'setValue', "Edited $pass"], null],
    [['code', 'value'], "Edited $pass"],
    [['doc', 'insertText', "Rich $pass"], null],
    [['doc', 'docJson'], ['content' => [['content' => [['text' => "Rich $pass"]]]]]],
    [['term', 'write', 'Before'], null],
    [['term', 'text'], "Before\n"],
    [['term', 'reset'], null],
    [['term', 'text'], "\n"],
    [['term', 'write', "Done $pass"], null],
    [['term', 'text'], "Done $pass\n"],
    [[], ['os' => $argv[1]]],
] as [$arguments, $answer]) {
    $calls = json_decode($frame, flags: JSON_THROW_ON_ERROR)->calls;
    $call = $calls[0];
    ensure(
        count($calls) === 1
        && $call->method === ($arguments === [] ? 'Platform.info' : 'Component.call')
        && $call->arguments === $arguments
        && !isset($seen[$call->id]),
        'Unexpected NSH call or reused request',
    );
    $seen[$call->id] = true;
    $frame = App::dispatch('', '__service_result', ['id' => $call->id, 'ok' => true, 'value' => $answer]);
}
$last = json_decode($frame, flags: JSON_THROW_ON_ERROR)->calls ?? [];
ensure(array_column($last, 'method') === ($argv[1] === 'ios' ? [] : ['Application.quit']), 'Wrong probe lifecycle');
