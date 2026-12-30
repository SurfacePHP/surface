<?php

declare(strict_types=1);

require __DIR__ . '/support.php';
require_once ROOT . '/scripts/plugins.php';
$installed = isset($argv[1]) ? realpath($argv[1]) : null;
ensure($installed === null || $installed && is_file("$installed/surface"), 'Expected a Linux SDK directory');
if ($installed !== null) {
    // support.php already loaded cli.php from the test sources. Ensure staging
    // uses exactly the same code as the installed development tools.
    foreach (['cli.php', 'plugins.php'] as $tool) {
        ensure(
            hash_file('sha256', ROOT . "/scripts/$tool") === hash_file('sha256', "$installed/$tool"),
            "Check out the matching SDK sources: $tool",
        );
    }
}
$runtime = $installed === null ? realpath(ROOT) : "$installed/sdk";
require "$runtime/autoload.php";

use Surface\App;
use Surface\DevClient;
use Surface\PreviewConnection;
use Surface\PreviewPlugins;
use Surface\PreviewTransport;

final class DevClientProbe
{
    public static array $calls = [];
    public static string $code = '';
}

/** Drop either a POST or its acknowledgement while keeping a real PHP worker. */
final class InterruptedDelivery implements Psr\Http\Client\ClientInterface
{
    public string $drop = '';
    public array $results = [];
    public array $probes = [];
    public int $loseResponses = 0;
    public array $lost = [];
    private readonly GuzzleHttp\Client $http;

    public function __construct()
    {
        $this->http = new GuzzleHttp\Client([
            'handler' => new GuzzleHttp\Handler\StreamHandler(),
            'proxy' => '',
            'allow_redirects' => false,
            'timeout' => 6,
        ]);
    }

    public function sendRequest(Psr\Http\Message\RequestInterface $request): Psr\Http\Message\ResponseInterface
    {
        $body = json_decode((string) $request->getBody(), flags: JSON_THROW_ON_ERROR);
        $request->getBody()->rewind();
        if (isset($body->checkPluginResult)) {
            ensure($body->action === 'snapshot' && !isset($body->value), 'Expected a status query without a result');
            $this->probes[] = $body->checkPluginResult;
        }
        if (($body->event ?? null) === '__service_result') {
            $this->results[] = $body->value->id;
            $drop = $this->drop;
            $this->drop = '';
            if ($drop !== '') {
                if ($drop === 'after') {
                    $this->http->sendRequest($request)->getBody()->close();
                }
                return new GuzzleHttp\Psr7\Response(503);
            }
        }
        $response = $this->http->sendRequest($request);
        if ($this->loseResponses > 0 && in_array($body->action, ['tick', 'snapshot'], true)) {
            $frame = json_decode((string) $response->getBody(), flags: JSON_THROW_ON_ERROR);
            $response->getBody()->rewind();
            if (($frame->snapshot->calls ?? []) !== []) {
                $this->lost[] = [$body, $frame->snapshot->calls];
                --$this->loseResponses;
                return new GuzzleHttp\Psr7\Response(503);
            }
        }
        return $response;
    }
}

function surface_native_call(string $plugin, string $operation, string $json): string
{
    if ($plugin === 'qr_scanner' && $operation === 'scan') {
        return json_encode(['ok' => true, 'value' => DevClientProbe::$code], JSON_THROW_ON_ERROR);
    }
    DevClientProbe::$calls[] = "$plugin.$operation";
    ensure($plugin === 'fixture' && $operation === 'read', 'Unexpected native operation');
    return '{"ok":true,"value":"device-result"}';
}

$dir = workspace('dev-client');
$sdk = $installed ?? "$dir/sdk";
$project = "$dir/project";
directory("$project/vendor/composer");
if ($installed === null) {
    directory($sdk);
    symlink($runtime, "$sdk/sdk");
    symlink(PHP_BINARY, "$sdk/php.bin");
    foreach (['cli.php', 'preview-server.php', 'preview-worker.php', 'watch-project.php'] as $script) {
        copy(ROOT . "/scripts/$script", "$sdk/$script");
    }
    copy(ROOT . '/scripts/surface-cli.sh', "$sdk/surface");
    chmod("$sdk/surface", 0755);
}
$source = <<<'PHP'
    <?php
    use Surface\{App, Native, Signal, Text};
    $client = new Surface\DevHttpClient(new GuzzleHttp\Client([
        'handler' => new GuzzleHttp\Handler\MockHandler([new GuzzleHttp\Psr7\Response(204)]),
    ]));
    $client->sendRequest(new GuzzleHttp\Psr7\Request('GET', 'https://example.org/private-path?secret=private-query'));
    $secret = new Signal('private-signal', key: 'session');
    $result = new Signal('pending', key: false);
    Native::request('fixture', 'read')->then(static fn($value) => $result->set($value));
    App::run(static fn() => new Text('result', 'First: ' . $result->get()));
    PHP;
file_put_contents("$project/app.php", $source);
writeJson("$project/composer.json", ['extra' => ['surfacephp' => ['devClient' => ['fixture' => ['read']]]]]);
writeJson("$project/vendor/composer/installed.json", [
    'packages' => [['name' => 'example/fixture', 'extra' => ['surfacephp' => ['plugin' => 'fixture']]]],
]);
directory("$dir/client/src");
copy("$runtime/src/DevClient.php", "$dir/client/src/DevClient.php");
stageDevClient($project, "$dir/client", 'Example (Dev)');
ensure(
    file_get_contents("$dir/client/src/DevClient.php") === file_get_contents("$runtime/src/DevClient.php"),
    'Unexpected bundled launcher',
);
$launcherDir = "$project/vendor/surfacephp/dev-client/src";
directory($launcherDir);
$customLauncher = isset($argv[2]) ? file_get_contents($argv[2]) : "<?php\n// project launcher\n";
ensure(is_string($customLauncher) && $customLauncher !== '', 'Missing custom launcher');
file_put_contents("$launcherDir/DevClient.php", $customLauncher);
$metadata = readJson("$project/vendor/composer/installed.json");
$metadata->packages[] = (object) ['name' => 'surfacephp/dev-client'];
writeJson("$project/vendor/composer/installed.json", (array) $metadata);
directory("$dir/custom/src");
copy("$runtime/src/DevClient.php", "$dir/custom/src/DevClient.php");
stageDevClient($project, "$dir/custom", 'Custom (Dev)');
ensure(file_get_contents("$dir/custom/src/DevClient.php") === $customLauncher, 'Custom launcher not staged');
ensure(
    !str_contains(file_get_contents("$dir/custom/app/dev.php"), 'surfacephp/dev-client'),
    'Launcher registered as plugin',
);
putenv("SURFACE_AUTOLOAD=$runtime/autoload.php");
if (isset($argv[2])) {
    require "$dir/custom/src/DevClient.php";
    require "$dir/custom/app/dev.php";
    $implementation = "$dir/custom/src/DevClient.php";
} else {
    require "$dir/client/app/dev.php";
    $implementation = "$runtime/src/DevClient.php";
}
ensure(new ReflectionClass(DevClient::class)->getFileName() === realpath($implementation), 'Wrong launcher loaded');
ensure(!str_contains(App::snapshot(), 'dev-scan'), 'QR control shown without a scanner');
ensure(str_contains(App::dispatch('dev-manual', 'click'), 'dev-connect'), 'Manual pairing unavailable');
App::dispatch('dev-back', 'click');
ensure(str_contains(App::dispatch('dev-setup', 'click'), 'adb reverse'), 'USB help missing');
ensure(str_contains(App::dispatch('dev-local', 'click'), '127.0.0.1:8765'), 'Missing USB address');
foreach ([new PreviewPlugins(), new PreviewPlugins([]), new PreviewPlugins(['fixture' => []])] as $stock) {
    $snapshot = (object) ['calls' => [(object) [
        'id' => 'test',
        'method' => 'Preview.plugin',
        'arguments' => ['fixture', 'read', new stdClass()],
    ]]];
    $blocked = null;
    $stock->process($snapshot, static function ($response) use (&$blocked) {
        $blocked = $response;
    });
    ensure($blocked['ok'] === false && !DevClientProbe::$calls, 'The default preview permissions were widened');
}
foreach ([
    'https://example.com:80',
    'http://8.8.8.8:8765',
    'http://127.0.0.1:8765/path',
    'http://127.0.0.1:0',
    "http://127.0.0.1:8765\0",
    'http://localhost:8765xx',
] as $bad) {
    try {
        DevClient::pairing(
            'surfacego://connect?' . http_build_query(['server' => $bad, 'token' => str_repeat('a', 43)]),
        );
        throw new RuntimeException('Invalid pairing accepted');
    } catch (InvalidArgumentException) {
    }
}
$process = proc_open(
    [$sdk . '/surface', 'dev', $project, '--port', '0', '--inspect'],
    [STDIN, ['pipe', 'w'], ['file', "$dir/inspect.log", 'w']],
    $pipes,
);
try {
    $url = trim(substr(fgets($pipes[1]), strlen('Surface Go: ')));
    $token = trim(substr(fgets($pipes[1]), strlen('Pairing token: ')));
    $code = 'surfacego://connect?' . http_build_query(['server' => $url, 'token' => $token]);
    ensure(DevClient::pairing($code) === [$url, $token], 'Pairing did not round trip');
    DevClientProbe::$code = $code;
    DevClient::run('QR test', ['qr_scanner' => null, 'fixture' => ['read']]);
    ensure(str_contains(App::snapshot(), 'dev-scan'), 'Missing QR control');
    ensure(str_contains(App::snapshot(), 'dev-qr-icon'), 'Missing QR icon');
    ensure(str_contains(App::dispatch('dev-plugins', 'click'), 'fixture'), 'Missing native plugin list');
    App::dispatch('dev-back', 'click');
    App::dispatch('dev-scan', 'press');
    ensure(str_contains(App::dispatch('dev-manual', 'click'), 'Opening camera'), 'Manual button enabled mid-scan');
    App::dispatch('dev-setup', 'click');
    $entered = App::dispatch('dev-local', 'click');
    ensure(str_contains($entered, 'Connect manually'), 'USB setup did not open the manual form');
    $manual = App::tick() ?? App::snapshot();
    ensure(str_contains($manual, 'Connect manually'), 'Late scan replaced the manual form');
    ensure(!str_contains($manual, $token), 'Late scan populated the manual token');
    App::dispatch('dev-back', 'click');
    App::dispatch('dev-scan', 'press');
    ensure(str_contains(App::tick() ?? '', 'dev-connect'), 'Scan must wait for user confirmation');
    $snapshot = App::dispatch('dev-connect', 'click');
    ensure(str_contains($snapshot, 'Dev Client') && !str_contains($snapshot, $token), 'Failed to pair');
    until(fn() => str_contains(App::tick() ?? '', 'First: device-result'), 'preview plugin response', 8);
    ensure(DevClientProbe::$calls === ['fixture.read'], 'Unexpected plugin dispatch count');
    file_put_contents("$project/app.php", str_replace('First:', 'Reloaded:', $source));
    until(fn() => str_contains(App::tick() ?? '', 'Reloaded: device-result'), 'hot reload', 8);
    $home = json_decode($snapshot)->root->children[0]->children[1]->id;
    $launcher = App::dispatch($home, 'click');
    ensure(str_contains($launcher, 'dev-scan') && !str_contains($launcher, $token), 'Home not restored');
    ensure(!str_contains(App::dispatch('dev-manual', 'click'), $token), 'Pairing token persisted');

    $http = new InterruptedDelivery();
    $connection = new PreviewConnection($url, $token, $http, new PreviewPlugins(['fixture' => ['read']]));
    $connection->snapshot();
    file_put_contents("$project/app.php", <<<'PHP'
        <?php
        use Surface\{App, Button, Native, Signal};
        $count = new Signal(0, key: false);
        $status = new Signal('Ready to transfer', key: false);
        App::run(static fn() => new Button('transfer', $status->value, static function () use ($count, $status) {
            Native::request('fixture', 'read')->then(static function ($value) use ($count, $status) {
                $status->value = 'Transfer ' . ++$count->value . ': ' . $value;
            });
        }));
        PHP);
    until(fn() => str_contains($connection->tick() ?? '', 'Ready to transfer'), 'recovery fixture', 8);
    $calls = count(DevClientProbe::$calls);
    foreach (['before', 'after', 'restart'] as $index => $failure) {
        $http->results = $http->probes = [];
        $http->drop = $failure;
        $connection->dispatch('transfer', 'click', null);
        ensure($connection->tick() === null && count($http->results) === 1, "Missing interrupted POST: $failure");
        if ($failure === 'restart') {
            file_put_contents("$project/app.php", <<<'PHP'
                <?php
                Surface\App::run(new Surface\Text('new', 'Replacement worker'));
                PHP);
            $other = new PreviewTransport($url, $token);
            until(fn() => $other->request(['action' => 'snapshot'])->root->id === 'new', 'worker replacement', 8);
            ensure(str_contains($connection->tick() ?? '', 'Replacement worker'), 'No replacement worker snapshot');
            $connection->tick();
        } else {
            $expected = 'Transfer ' . ($index + 1) . ': device-result';
            until(fn() => str_contains($connection->tick() ?? '', $expected), "Recovery $failure", 8);
        }
        $id = $http->results[0];
        ensure($http->probes === [$id], 'Missing request status check');
        ensure($http->results === ($failure === 'before' ? [$id, $id] : [$id]), "Unexpected retry: $failure");
        ensure(count(DevClientProbe::$calls) === ++$calls, "Device operation repeated: $failure");
    }
    echo "Plugin result recovered before delivery, after acknowledgement loss and after worker restart\n";

    // A slow worker can finish starting after the handheld has given up
    // waiting for its tick. The discarded response owns both one-shot calls.
    $reload = <<<'PHP'
        <?php
        use Surface\{App, Native, Nsh, Signal, Text};
        $status = new Signal('waiting', key: false);
        $device = new Signal('pending', key: false);
        Nsh::call('Platform.info', [], static fn($info) => $status->set($info['os']));
        Native::request('fixture', 'read')->then(static fn($value) => $device->set($value));
        App::run(static fn() => new Text('fresh', $status->value . ' ' . $device->value));
        PHP;
    $http->loseResponses = 2;
    $http->results = [];
    file_put_contents("$project/app.php", $reload);
    $recovered = until(
        static function () use ($connection) {
            $json = $connection->tick();
            return $json === null ? false : json_decode($json, flags: JSON_THROW_ON_ERROR);
        },
        'lost reload and interrupted snapshot',
        12,
    );
    ensure(
        count($http->lost) === 2
        && count($recovered->calls ?? []) === 1
        && $recovered->calls[0]->method === 'Platform.info',
        'Lost startup calls during reload',
    );
    [[$poll, $first], [$repeat, $second]] = $http->lost;
    ensure(
        $poll->action === 'tick'
        && $repeat->action === 'snapshot'
        && $repeat->recoverPoll === $poll->pollId
        && $first == $second
        && $first[0] == $recovered->calls[0]
        && $first[1]->method === 'Preview.plugin',
        'Different startup calls on reconnect',
    );
    $connection->dispatch('', '__service_result', [
        'id' => $first[0]->id,
        'ok' => true,
        'value' => ['os' => 'ios'],
    ]);
    until(fn() => str_contains($connection->tick() ?? '', 'ios device-result'), 'both startup responses', 8);
    ensure(
        $http->results === [$first[0]->id, $first[1]->id] && count(DevClientProbe::$calls) === ($calls + 1),
        'Repeated device operation after reconnect',
    );
    $probe = new PreviewTransport($url, $token);
    $recover = static fn($key) => $probe->request(['action' => 'snapshot', 'recoverPoll' => $key]);
    ensure(($recover($poll->pollId)->calls ?? []) === [], 'Replayed an acknowledged call');
    foreach (['missing', 'different', 'changed'] as $stage) {
        $id = bin2hex(random_bytes(16));
        file_put_contents("$project/app.php", "$reload\n// $stage");
        $frame = until(
            static fn() => $probe->request(['action' => 'tick', 'pollId' => $id]),
            "Pending poll: $stage",
            8,
        );
        ensure(count($frame->calls) === 2, 'Missing pending poll fixture');
        if ($stage === 'changed') {
            file_put_contents("$project/app.php", "<?php Surface\\App::run(new Surface\\Text('last', 'New worker'));");
            ensure($recover($id)->root->id === 'last', 'A new worker received old calls');
        } else {
            $next = $stage === 'missing'
                ? $probe->request(['action' => 'snapshot'])
                : $recover(bin2hex(random_bytes(16)));
            ensure(($next->calls ?? []) === [], 'Delivered calls to an unrelated client');
        }
        ensure(($recover($id)->calls ?? []) === [], 'Stale recovery ticket');
    }
    echo "Reload recovered two lost frames with one device operation; unrelated and replaced workers isolated\n";
} finally {
    stopTest($process);
}
$logs = file_get_contents("$dir/inspect.log");
foreach ([
    '[UI] text #result',
    '[State] key:session',
    '[HTTP] GET example.org → 204',
    'DEV: snapshot',
    'fixture.read completed',
] as $marker) {
    ensure(str_contains($logs, $marker), "Missing inspector output: $marker");
}
ensure(!str_contains($logs, 'private-') && !str_contains($logs, $token), 'Private values reached the inspector');
echo "Dev Client pairing, native permissions, request dispatch, hot reload and Home passed\n";
