<?php

declare(strict_types=1);

// The standalone Studio repository at scripts/studio-revision calls Composer
// directly. The offline SDK needs the same worker as the local Studio checkout.
// Keep both sides pinned and only change the copy written to the SDK ZIP.
// The SDK build first applies scripts/studio-formats.patch to the pinned archive.
const STUDIO_BASE_WORKER = '08053f7c02415dea8bf67185a5ebacfe075096b8c48a0a9a4e0914b8b507259d';
const STUDIO_CATALOG_WORKER = 'e4ed9e9743ce64e1ec55d4c03935b50a1a604d20bc39eed10d632499f91940a0';

function studioCatalogWorker(string $source): string
{
    $source = str_replace("\r\n", "\n", $source);
    $hash = hash('sha256', $source);
    if ($hash === STUDIO_CATALOG_WORKER) {
        return $source;
    }
    if ($hash !== STUDIO_BASE_WORKER) {
        throw new RuntimeException('Unexpected Studio Release.php. Check scripts/studio-revision and the catalog integration.');
    }
    $composer = <<<'PHP'
                'plugin-add', 'plugin-remove' => $this->call(['composer', $task === 'plugin-add' ? 'require' : 'remove',
                    '--no-interaction', '--no-scripts', '--no-plugins', $arg], [], $this->project),
PHP;
    $dispatch = <<<'PHP'
                'plugin-add', 'plugin-remove' => $this->plugin($task, $arg),
PHP;
    $plugin = <<<'PHP'
    private function plugin(string $task, string $package): void
    {
        if (is_file("$this->sdk/local-plugins.php") && (is_file("$this->sdk/catalog.sha256") || getenv('SURFACE_PLUGIN_CATALOG'))) {
            $this->call([PHP_BINARY, "$this->sdk/local-plugins.php", $task === 'plugin-add' ? 'add' : 'remove', $package], [], $this->project);
            return;
        }
        $this->call(['composer', $task === 'plugin-add' ? 'require' : 'remove',
            '--no-interaction', '--no-scripts', '--no-plugins', $package], [], $this->project);
    }
PHP;
    $anchor = '    private function desktop(): void';
    $result = str_replace([$composer, $anchor], [$dispatch, $plugin . "\n\n" . $anchor], $source, $count);
    if ($count !== 2 || hash('sha256', $result) !== STUDIO_CATALOG_WORKER) {
        throw new RuntimeException('Unable to prepare the pinned Studio catalog worker.');
    }
    return $result;
}
