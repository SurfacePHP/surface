<?php
declare(strict_types=1);
require __DIR__.'/server.php';
$public = realpath(ROOT.'/tests/fixtures/web/public');
$dir = workspace('web');
$simulator = ($argv[1] ?? null) === PHP_BINARY && ($argv[2] ?? null) === __DIR__.'/ios.php';
// Allow the simulator launch (300s), diagnostics or backoff, and the 60s result wait.
$hostTimeout = $simulator ? 450 : 90;
$address = freeAddress();
$token = bin2hex(random_bytes(32));
$env = ['SURFACE_WEB_HOST' => $address, 'SURFACE_WEB_TOKEN' => $token, 'SURFACE_WEB_ENTRY' => "$public/index.php", 'SURFACE_WEB_PUBLIC' => $public];
$sessions = str_replace('\\', '/', $dir).'/sessions';
mkdir($sessions, 0700);
// PHP parses -d as INI syntax. Windows temporary paths can include RUNNER~1.
$server = proc_open([PHP_BINARY, '-n', '-d', 'session.save_path="'.addcslashes($sessions, '"$').'"', '-S', $address, '-t', $public,
    ROOT.'/runtime/web-router.php'], [STDIN, STDOUT, STDERR], $pipes, null, $env + getenv());
try {
    waitServer($server, $address);
    putenv("SURFACE_TEST_URL=http://$address/__surface_launch/$token");
    putenv("SURFACE_TEST_PROFILE=$dir/browser");
    putenv('SURFACE_TEST_SCRIPT='.file_get_contents(__DIR__.'/desktop.js'));
    $probe = proc_open(array_slice($argv, 1), [STDIN, STDOUT, STDERR], $pipes);
    try {
        $status = until(function () use ($probe) {
            $status = proc_get_status($probe);
            return $status['running'] ? null : $status;
        }, $simulator ? 'iOS WKWebView host' : 'desktop WebView host', $hostTimeout);
        ensure($status['exitcode'] === 0, 'WebView host failed');
    } finally {
        stopTest($probe);
        if (PHP_OS_FAMILY === 'Windows') {
            // WebView2 helper processes can retain profile handles past form closure.
            until(static function () use ($dir) {
                try {
                    if (is_dir("$dir/browser")) {
                        removeTree("$dir/browser");
                    }
                    return true;
                } catch (RuntimeException $e) {
                    if (!str_contains($e->getMessage(), 'Permission denied')
                        && !str_contains($e->getMessage(), 'Resource temporarily unavailable')) {
                        throw $e;
                    }
                    return false;
                }
            }, 'WebView2 profile release', 15);
        }
    }
} finally {
    stopTest($server);
}
