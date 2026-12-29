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
[, $y] = $ui->point('Unassigned');
$ui->command('key', 'tab');
$ui->shot('focused');
$ui->command('key', 'ctrl', 'k');
// Read the PHP value on its own line. The widget above it renders a
// platform-specific shortcut label even when no change handler ran.
$recorded = until(static function () use ($ui, $y) {
    $shot = $ui->shot('recorded');
    $target = "$ui->dir/line.png";
    $crop = getimagesize($shot)[0] . 'x28+0+' . max(0, $y - 14);
    foreach ([400, 300, 500] as $scale) {
        run(['magick', $shot, '-crop', $crop, '+repage', '-colorspace', 'gray', '-resize', "$scale%", $target]);
        $line = textOf(words($target, 7));
        echo "Shortcut line ($scale%): ", json_encode($line, JSON_THROW_ON_ERROR), "\n";
        if (str_replace(' ', '', $line) === 'Recorded:ctrl+k') {
            return $line;
        }
    }
    return null;
}, 'Missing Recorded: ctrl+k', 15);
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
