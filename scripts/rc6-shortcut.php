<?php

declare(strict_types=1);

require_once __DIR__ . '/../tests/display.php';
require_once ROOT . '/tests/process.php';

// Drive the installed CLI and the example from the kit, on a private display.
$example = 'examples/nsh-shortcut';
ensure(is_executable(SDK) && is_file("$example/app.php") && getenv('SURFACE_TEST_XVFB') === '/usr/bin/Xvfb'
    && trim(output(['ip', 'route'])) === '', 'Expected isolated Linux rehearsal');
$ui = new TestDisplay($argv[1]);
$ui->start([SDK, 'run', $example], 'Surface Shortcuts');
$pid = $ui->pid();
$initial = $ui->visible('initial', 'Unassigned');
$ui->command('key', 'tab');
$ui->command('key', 'ctrl', 'k');
$recorded = $ui->visible('recorded', 'Recorded: ctrl+k');
$ui->command('key', 'backspace');
$cleared = $ui->visible('cleared', 'Unassigned');
ensure($pid === $ui->pid(), 'Example restarted');
$ui->close();
testReport("$ui->artifacts/events.json", [
    'sha256' => hash_file('sha256', "$example/app.php"),
    'events' => compact('initial', 'recorded', 'cleared'),
    'status' => 'PASS',
]);
echo "PASS ShortcutInput: Unassigned, Recorded: ctrl+k, Unassigned\n";
