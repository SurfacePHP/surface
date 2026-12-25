<?php

declare(strict_types=1);

require __DIR__ . '/display.php';
$ui = new TestDisplay(getenv('SURFACE_WEB_EVIDENCE') ?: ROOT . '/.surface/web-gui-test');
$ui->env['HOME'] = $ui->dir;
$project = "$ui->dir/web-project";
$hybrid = in_array('--hybrid', $argv, true);
if ($hybrid) {
    run([SDK, 'init', $project, '--hybrid']);
} else {
    copyTree(ROOT . '/tests/fixtures/web', $project);
    run([SDK, 'wrap', $project, '--prepare']);
}
$config = readJson("$project/surface.web.json");
ensure($config->mode === ($hybrid ? 'hybrid' : 'web') && $config->public === 'public', 'Incorrect Web Mode');
$bundle = "$ui->dir/bundle";
run([SDK, 'build', $project, $bundle]);
if ($hybrid || is_file(dirname(SDK) . '/web-cli-only')) {
    ensure(is_file("$bundle/lib/libphp.so") === $hybrid, 'Wrong PHP runtime for the selected mode');
}
ensure(!is_file("$bundle/surface-watch"), 'Unexpected SDK helper in an exported application');
removeTree($project);
$ui->start(["$bundle/surface"], $config->title, size: [960, 700]);
if ($hybrid) {
    $ui->visible('native', 'Native screen');
    $ui->press('website');
    $ui->visible('page', 'Local PHP page');
    $ui->press('Return');
    $ui->visible('returned', 'Native screen');
} else {
    $ui->visible('initial', 'frontend javascript ready');
    $ui->press('Message', 100, 42);
    $ui->type('surface test');
    $ui->press('Save');
    $text = $ui->visible('submitted', 'saved: surface test');
    ensure(str_contains(strtolower($text), 'submissions: 1'), $text);
    $ui->close();
}
echo "Web Mode GUI integration tests passed\n";
