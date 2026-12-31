<?php

declare(strict_types=1);

require_once __DIR__ . '/../../tests/display.php';
require_once ROOT . '/tests/process.php';

ensure(PHP_OS_FAMILY === 'Linux' && is_executable(SDK) && getenv('SURFACE_TEST_XVFB') === '/usr/bin/Xvfb'
    && trim(output(['ip', 'route'])) === '' && preg_match('/^\d+: lo:/D', output(['ip', '-o', 'link', 'show']))
    && substr_count(output(['ip', '-o', 'link', 'show']), "\n") === 1, 'Expected loopback only');
$ui = new TestDisplay($argv[1]);
$home = $ui->dir;
$ui->env = [
    'HOME' => $home, 'XDG_CONFIG_HOME' => "$home/config", 'XDG_DATA_HOME' => "$home/data",
    'XDG_DATA_DIRS' => "$home/system", 'XDG_CONFIG_DIRS' => "$home/settings", 'GIO_USE_PORTALS' => '0',
    'SURFACE_TEST_HANDLER' => 'isolated-xdg', 'GSETTINGS_SCHEMA_DIR' => '/usr/share/glib-2.0/schemas',
    'SURFACE_APP_ID' => 'dev.surfacephp.test.links', 'SURFACE_APP_LABEL' => 'Links',
    'SURFACE_APP_VERSION' => '1.2.3', 'SURFACE_APP_BUILD' => '42',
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
    # Each launch publishes one complete receipt, even when the same URI is sent twice.
    receipt="$(mktemp "$SURFACE_TEST_CALLBACKS/pending.XXXXXXXX")"
    printf '%s' "$1" > "$receipt"
    mv "$receipt" "$SURFACE_TEST_CALLBACKS/received.${receipt##*.}"
    SH);
chmod("$home/receive", 0700);
$binding = 'surface-test.desktop';
$types = array_map(fn($scheme) => "x-scheme-handler/$scheme", ['http', 'mailto', 'tel', 'sms']);
$mime = implode(';', $types);
file_put_contents("$applications/$binding", "[Desktop Entry]\nType=Application\nName=Surface Test\nExec=$home/receive %u\nMimeType=$mime;\n");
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
copy(__DIR__ . '/xdg-app.php', "$project/app.php");
output([SDK, 'build', $project, $bundle], $home, $ui->env);
removeTree($project);
$fixture = hash_file('sha256', __DIR__ . '/xdg-app.php');
unset($ui->env['SURFACE_APP_ID'], $ui->env['SURFACE_APP_LABEL'], $ui->env['SURFACE_APP_VERSION'], $ui->env['SURFACE_APP_BUILD']);
ensure($fixture === hash_file('sha256', "$bundle/app/app.php"), 'Wrong standalone application');
$expected = ['http://127.0.0.1:18765/check?source=kit', 'mailto:demo@example.invalid?subject=Demo&body=A%20%26%20B',
    'tel:+12025550123', 'sms:+12025550123'];
sort($expected);
$deliveries = static function (string $out): array {
    $actual = array_map('file_get_contents', glob("$out/received.*"));
    sort($actual);
    return $actual;
};
foreach ([1, 2] as $pass) {
    $out = "$home/results$pass";
    directory($out);
    $ui->env['SURFACE_TEST_CALLBACKS'] = $out;
    // OpenURI may start the handler from the portal's activation environment.
    // Keep the app's profile, but never reuse the first launch's session or sockets.
    $ui->env['XDG_RUNTIME_DIR'] = temporary($home, "runtime$pass-");
    $ui->start(['dbus-run-session', '--', "$bundle/surface"], 'Surface Host', "host-$pass");
    until(fn() => $ui->pid() && is_file("$out/result.json"), 'Six NSH callbacks', 15);
    $result = readJson("$out/result.json");
    $values = $result->values;
    ensure(count($result->ids) === 6 && count(array_unique($result->ids)) === 6
        && array_all((array) $values, fn($v) => $v->error === null), 'Invalid host response');
    foreach (['web', 'email', 'phone', 'sms'] as $op) {
        ensure($values->$op->value === true, "URI rejected: $op");
    }
    try {
        until(fn() => count($deliveries($out)) >= 4, "Four URI deliveries on launch $pass", 15);
    } catch (RuntimeException $error) {
        $received = $deliveries($out);
        $missing = array_map(static fn($uri) => parse_url($uri, PHP_URL_SCHEME), array_diff($expected, $received));
        echo "Launch $pass: GTK accepted four URIs, received ", count($received),
            ', pending files ', count(glob("$out/pending.*")), ', missing schemes: ', implode(', ', $missing), "\n";
        throw $error;
    }
    $ui->close();
    $actual = $deliveries($out);
    ensure($actual === $expected, 'Wrong or duplicate callback URI');
    $path = $values->directory->value;
    ensure(is_string($path) && str_starts_with($path, "$home/") && !in_array('..', explode('/', $path), true),
        'Expected a data directory in the temporary profile');
    directory($path);
    ensure(str_starts_with(realpath($path), "$home/"), 'Data directory escaped profile');
    $marker = "$path/links-test";
    if ($pass === 1) {
        ensure(!file_exists($marker) && file_put_contents($marker, $fixture) === 64, 'Cannot create data marker');
    } else {
        ensure(file_get_contents($marker) === $fixture && unlink($marker), 'Failed to restore and remove marker');
    }
    $info = $values->current;
    ensure((array) $info->value === ['id' => 'dev.surfacephp.test.links', 'name' => 'Links', 'version' => '1.2.3',
        'build' => 42, 'development' => true] && $info->name === 'Links' && $info->label === '1.2.3 (42)',
        'Unexpected standalone AppInfo or formatting');
    $observations[] = ['info' => $info, 'directory' => substr($path, strlen($home)), 'received' => $actual];
    echo "PASS $pass: four GTK deliveries, directory, metadata present\n";
}
foreach ([1, 2] as $pass) {
    $out = "$home/results$pass";
    ensure(glob("$out/pending.*") === [] && $deliveries($out) === $expected, "Late or unfinished URI on launch $pass");
}
ensure($observations[0] == $observations[1], 'Inconsistent results across launches');
testReport("$ui->artifacts/host.json", compact('fixture', 'observations'));
