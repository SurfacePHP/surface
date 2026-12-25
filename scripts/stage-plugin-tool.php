<?php

declare(strict_types=1);

require __DIR__ . '/cli.php';

$skeleton = dirname(__DIR__) . '/tools/plugin-skeleton';
if (!is_file("$skeleton/LICENSE")) {
    fwrite(STDERR, "Initialize tools/plugin-skeleton to include the plugin generator.\n");
    exit();
}
$sdk = $argv[1];
ensure(is_dir($sdk), 'Expected an SDK destination');
foreach (['build.php', 'plugin.php'] as $file) {
    copy(__DIR__ . "/$file", "$sdk/$file");
}
directory("$sdk/plugin-skeleton/templates");
copy("$skeleton/LICENSE", "$sdk/plugin-skeleton/LICENSE");
foreach (['README.md', 'banner.svg', 'android.java', 'android.php', 'feature.php'] as $name) {
    copy("$skeleton/templates/$name.tpl", "$sdk/plugin-skeleton/templates/$name.tpl");
}
