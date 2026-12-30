<?php

declare(strict_types=1);

require_once __DIR__ . '/../../tests/display.php';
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
$crop = (getimagesize("$ui->artifacts/initial.png")[0] - 24) . 'x24+12+' . max(0, $y - 12);
$pixels = static function (string $shot) use ($crop, $ui): string {
    run(['magick', $shot, '-crop', $crop, '+repage', '-depth', '8', "rgb:$ui->dir/label.rgb"]);
    return hash_file('sha256', "$ui->dir/label.rgb");
};
$empty = $pixels("$ui->artifacts/initial.png");
$ui->command('key', 'tab');
$ui->shot('focused');
$ui->command('key', 'ctrl', 'k');
// Read the PHP value on its own line. The widget above it renders a
// platform-specific shortcut label even when no change handler ran.
$observed = until(static function () use ($ui, $crop, $pixels, $empty) {
    $shot = $ui->shot('recorded');
    $digest = $pixels($shot);
    if ($digest === $empty) {
        return null;
    }
    $target = "$ui->dir/line.png";
    run(['magick', $shot, '-crop', $crop, '+repage', '-colorspace', 'gray', '-resize', '400%', $target]);
    $line = textOf(words($target, 7));
    echo "Shortcut OCR: ", json_encode($line, JSON_THROW_ON_ERROR), "\n";
    return str_starts_with($line, 'Recorded:') ? $digest : null;
}, 'Missing recorded shortcut', 15);
$ui->command('key', 'backspace');
$cleared = $ui->visible('cleared', 'Unassigned');
ensure($pid === $ui->pid() && $pixels("$ui->artifacts/cleared.png") === $empty, 'Example restarted or failed to clear');
$ui->close();

// Tesseract reads lowercase L as I on this runner. Compare the original
// application's exact RGB label with both spellings rendered on the same
// display. Only the separate reference projects have a prefilled signal.
foreach (['correct' => 'ctrl+k', 'incorrect' => 'ctri+k'] as $name => $value) {
    $dir = "$ui->dir/$name";
    directory($dir);
    $code = str_replace("new Signal('')", "new Signal('$value')", file_get_contents("$example/app.php"), $count);
    ensure($count === 1 && file_put_contents("$dir/app.php", $code) === strlen($code), 'Changed shortcut fixture');
    $ui->start([SDK, 'run', $dir], 'Surface Shortcuts', $name);
    $ui->visible($name, 'Recorded:');
    $references[$name] = $pixels("$ui->artifacts/$name.png");
    $ui->close();
}
echo "Shortcut RGB: $observed, ctrl+k=$references[correct], ctri+k=$references[incorrect]\n";
ensure($observed === $references['correct'] && $observed !== $references['incorrect']
    && $empty !== $references['incorrect'], 'Wrong recorded shortcut');
$recorded = 'Recorded: ctrl+k';
testReport("$ui->artifacts/events.json", [
    'sha256' => hash_file('sha256', "$example/app.php"),
    'pixels' => compact('crop', 'empty', 'observed', 'references'),
    'events' => compact('initial', 'recorded', 'cleared'),
    'status' => 'PASS',
]);
echo "PASS ShortcutInput: Unassigned, Recorded: ctrl+k, Unassigned\n";
