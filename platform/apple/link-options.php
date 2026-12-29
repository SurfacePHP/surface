<?php

declare(strict_types=1);

require __DIR__ . '/../../scripts/build.php';
$config = $argv[1];
$ios = ($argv[2] ?? 'ios') === 'ios';
$prefix = dirname($config, 2);
ensure(str_starts_with($prefix, '/') && !preg_match('/\s/', $prefix)
    && trim(output([$config, '--prefix'])) === $prefix, "Stale PHP prefix; rebuild PHP at $prefix");
// PHP_LIB_DIR already adds this exact search path to Cargo. Never import host paths.
$flags = trim(output([$config, '--ldflags']));
ensure($flags === '' || $flags === "-L$prefix/lib", "Unsupported PHP linker flags: $flags");
$flags = preg_split('/\s+/', trim(output([$config, '--libs'])), flags: PREG_SPLIT_NO_EMPTY);
$libs = [];
$static = ['zip', 'ssl', 'crypto'];
while ($flags) {
    $flag = array_shift($flags);
    if (preg_match('/^-l([a-zA-Z0-9_+.-]+)$/D', $flag, $match)) {
        $name = $match[1];
        $libs[] = in_array($name, $static, true) ? "static=$name" : $name;
    } else {
        ensure($flag === '-framework' && preg_match('/^\w+$/D', $flags[0] ?? ''), "Unsupported PHP library flag: $flag");
        $libs[] = 'framework=' . array_shift($flags);
    }
}
if ($ios) {
    foreach ($static as $name) {
        $file = "$prefix/lib/lib$name.a";
        ensure(in_array("static=$name", $libs, true) && is_file($file) && filesize($file) > 0,
            "Missing static PHP dependency $file; rebuild iOS PHP");
    }
    ensure(in_array('z', $libs, true), 'Missing iOS SDK zlib dependency');
}
echo implode(' ', $libs) . "\n";
