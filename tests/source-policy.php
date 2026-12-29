<?php

declare(strict_types=1);

require_once __DIR__ . '/support.php';
require_once ROOT . '/scripts/source-policy.php';

function rejectSource(Closure $action): void
{
    try {
        $action();
    } catch (RuntimeException $error) {
        ensure(str_contains($error->getMessage(), 'Disallowed'), 'Unexpected refusal: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Forbidden input was accepted');
}

$dir = workspace('source-policy');
$ext = '.' . 'p' . 'y';
$command = 'py' . 'thon';
foreach ([
    'test' . $ext,
    'a\\b' . $ext . 'c',
    'a/venv/bin/entry',
    'lib/thing.whl',
    'test.ipynb',
    'src/__pycache__/cache',
    'pyproject.toml',
    'requirements-dev.txt',
    'Pipfile.lock',
] as $name) {
    rejectSource(fn() => checkSourceName($name));
}
foreach ([
    "#!/usr/bin/env {$command}3",
    "$command -V",
    "script: /bin/{$command}3.12",
    "uses: actions/setup-$command@v5",
    "run: {$command}.exe",
    'bin/run' . $ext,
    'run: pi' . 'p install tool',
    '["pi' . 'p", "install", "tool"]',
] as $text) {
    rejectSource(fn() => checkSourceText('workflow.yml', $text));
}
checkSourceText('configure', '--without-' . $command);
checkSourceText('script', '#!/usr/bin/env php');
checkSourceText('screen.rs', 'let (features, multi, pip) = (Vec::new(), false, false);');
checkSourceText('window.php', "new Button('pip', 'Mini player');");
checkSourceText('guide.md', 'Request activity PiP on supported devices');
checkSourceText('policy', file_get_contents(ROOT . '/scripts/source-policy.php'));
$language = ucfirst($command);
$credit = "This library is heavily inspired by {$language}'s [Logbook](https://logbook.readthedocs.io/en/stable/)";
$readme = 'sdk/vendor/monolog/monolog/README.md';
checkSourceText($readme, $credit);
rejectSource(fn() => checkSourceText($readme, "$credit; $command -V"));
rejectSource(fn() => checkSourceText($readme, "$credit\n$command -V"));
rejectSource(fn() => checkSourceText($readme, "run: '$command'"));
$comment = ' * Based on https://github.com/jquast/wcwidth, a ' . ucfirst($command) . ' implementation of wcwidth';
$finder = ' *     $finder->name([\'test' . $ext . '\', \'test.php\'])';
foreach (['string/AbstractUnicodeString.php' => $comment, 'finder/Finder.php' => $finder] as $name => $doc) {
    $path = "studio/vendor/symfony/$name";
    checkSourceText($path, $doc);
    rejectSource(fn() => checkSourceText($path, "$doc; $command -V"));
    rejectSource(fn() => checkSourceText('workflow.yml', $doc));
}
checkSourceText('image', "\0$command");
checkSourceName('app/copy.php');
$archive = static function (string $name, string $bytes) use ($dir): string {
    $path = "$dir/" . bin2hex(random_bytes(6)) . '.zip';
    $zip = new ZipArchive();
    ensure(
        $zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) === true
        && $zip->addFromString($name, $bytes)
        && $zip->close(),
        'Cannot prepare archive fixture',
    );
    return $path;
};
checkSourceZip($archive('assets/inner.zip', file_get_contents($archive('demo.php', '<?php echo 42;'))));
rejectSource(fn() => checkSourceZip($archive('tools.aar', file_get_contents($archive('bad' . $ext, '')))));
rejectSource(fn() => checkSourceZip($archive('large.sh', str_repeat("#\n", 2100000) . "$command -V")));
echo "PASS: disallowed inputs, command references, large text and nested archives\n";
