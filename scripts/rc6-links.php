<?php

declare(strict_types=1);

require_once __DIR__ . '/../tests/display.php';
require_once ROOT . '/tests/process.php';

ensure(PHP_OS_FAMILY === 'Linux' && is_executable(SDK) && getenv('SURFACE_TEST_XVFB') === '/usr/bin/Xvfb'
    && trim(output(['ip', 'route'])) === '' && preg_match('/^\d+: lo:/D', output(['ip', '-o', 'link', 'show']))
    && substr_count(output(['ip', '-o', 'link', 'show']), "\n") === 1, 'Expected loopback only');
$ui = new TestDisplay($argv[1]);
$home = $ui->dir;
$ui->env = [
    'HOME' => $home, 'XDG_CONFIG_HOME' => "$home/config", 'XDG_DATA_HOME' => "$home/data",
    'XDG_DATA_DIRS' => "$home/system", 'XDG_CONFIG_DIRS' => "$home/settings", 'GIO_USE_PORTALS' => '0',
    'RC6_HANDLER' => 'isolated-xdg', 'GSETTINGS_SCHEMA_DIR' => '/usr/share/glib-2.0/schemas',
] + $ui->env;
$applications = "$home/data/applications";
foreach ([$applications, "$home/config", "$home/system", "$home/settings"] as $folder) {
    directory($folder);
}
// No browser, mailer or dialer. Only this temporary receiver is registered.
file_put_contents("$home/receive", <<<'SH'
    #!/bin/sh
    set -eu
    test "$#" -eq 1
    printf '%s\n' "$1" >> "$RC6_CALLBACKS/received"
    SH);
chmod("$home/receive", 0700);
$binding = 'rc6.desktop';
$types = array_map(fn($scheme) => "x-scheme-handler/$scheme", ['http', 'mailto', 'tel', 'sms']);
$mime = implode(';', $types);
file_put_contents("$applications/$binding", "[Desktop Entry]\nType=Application\nName=RC6\nExec=$home/receive %u\nMimeType=$mime;\n");
$defaults = "[Default Applications]\n";
foreach ($types as $type) {
    $defaults .= "$type=$binding;\n";
}
file_put_contents("$home/config/mimeapps.list", $defaults);
run(['update-desktop-database', $applications]);
foreach ($types as $type) {
    $line = explode("\n", output(['gio', 'mime', $type], $home, $ui->env))[0];
    ensure(str_ends_with($line, ": $binding"), "Unconfirmed temporary handler: $line");
}
$project = "$home/Source";
$bundle = "$home/Export";
output([SDK, 'new', $project], $home, $ui->env);
output([SDK, 'plugin', 'add', 'app-info', 'url-launcher'], $project, $ui->env);
copy(__DIR__ . '/rc6-host.php', "$project/app.php");
output([SDK, 'build', $project, $bundle], $home, $ui->env);
removeTree($project);
$fixture = hash_file('sha256', __DIR__ . '/rc6-host.php');
ensure($fixture === hash_file('sha256', "$bundle/app/app.php"), 'Wrong standalone application');
$expected = ['http://127.0.0.1:18765/check?source=kit', 'mailto:demo@example.invalid?subject=Demo&body=A%20%26%20B',
    'tel:+12025550123', 'sms:+12025550123'];
sort($expected);
foreach ([1, 2] as $pass) {
    $out = "$home/results$pass";
    directory($out);
    $ui->env['RC6_CALLBACKS'] = $out;
    $ui->start(["$bundle/surface"], 'Surface Host', "host-$pass");
    until(fn() => $ui->pid() && is_file("$out/result.json"), 'Six NSH callbacks', 15);
    $result = readJson("$out/result.json");
    $values = $result->values;
    ensure(count($result->ids) === 6 && count(array_unique($result->ids)) === 6
        && array_all((array) $values, fn($v) => $v->error === null), 'Invalid host response');
    foreach (['web', 'email', 'phone', 'sms'] as $op) {
        ensure($values->$op->value === true, "URI rejected: $op");
    }
    until(fn() => is_file("$out/received") && count(file("$out/received")) >= 4, 'Four URI deliveries', 15);
    $ui->close();
    $actual = file("$out/received", FILE_IGNORE_NEW_LINES);
    sort($actual);
    ensure($actual === $expected, 'Wrong or duplicate callback URI');
    $path = $values->directory->value;
    ensure(is_string($path) && str_starts_with($path, "$home/") && !in_array('..', explode('/', $path), true),
        'Expected a data directory in the temporary profile');
    directory($path);
    ensure(str_starts_with(realpath($path), "$home/"), 'Data directory escaped profile');
    $marker = "$path/rc6-test";
    if ($pass === 1) {
        ensure(!file_exists($marker) && file_put_contents($marker, $fixture) === 64, 'Cannot create data marker');
    } else {
        ensure(file_get_contents($marker) === $fixture && unlink($marker), 'Failed to restore and remove marker');
    }
    $info = $values->current;
    if ($info->value !== null) {
        $meta = $info->value;
        $label = $meta->build === null ? $meta->version
            : ($meta->version === null ? "Build $meta->build" : "$meta->version ($meta->build)");
        ensure(is_bool($meta->development) && $info->name === ($meta->name ?? $meta->id) && $info->label === $label,
            'Unexpected metadata formatting');
    }
    $observations[] = ['info' => $info, 'directory' => substr($path, strlen($home)), 'received' => $actual];
    echo "PASS $pass: four GTK deliveries, directory, metadata ", $info->value === null ? 'unavailable' : 'present', "\n";
}
ensure($observations[0] == $observations[1], 'Inconsistent results across launches');
testReport("$ui->artifacts/host.json", compact('fixture', 'observations'));
