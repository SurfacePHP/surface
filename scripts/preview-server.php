<?php

declare(strict_types=1);

require __DIR__ . '/watch-project.php';

const MAX_MESSAGE = 8 * 1024 * 1024;

define(
    'SDK_VERSION',
    is_file(__DIR__ . '/sdk-version') ? trim(file_get_contents(__DIR__ . '/sdk-version')) : 'development',
);

function previewLog(string $level, string $message): void
{
    $text = preg_replace('/[\p{C}\p{Zl}\p{Zp}]/u', ' ', $message);
    fwrite(STDERR, "[Surface Go] $level: " . substr($text, 0, 2000) . "\n");
}

function requirements(object $snapshot): array
{
    $required = [];
    foreach (['safeArea', 'avoidKeyboard', 'autoScale', 'watchScreen'] as $flag) {
        if (property_exists($snapshot, $flag)) {
            $required['adaptive-ui'] = $flag === 'watchScreen' ? 'App::screen()' : $flag;
        }
    }
    foreach ($snapshot->calls ?? [] as $call) {
        if (str_starts_with($call->method, 'Screen.')) {
            $required['window-controls'] = $call->method;
        }
    }
    $pending = [$snapshot->root ?? null];
    while ($pending) {
        $node = array_pop($pending);
        array_push($pending, ...$node->children ?? []);
        $props = $node->props ?? null;
        if (empty($props->component)) {
            continue;
        }
        $attributes = array_keys((array) ($props->attributes ?? []));
        if (in_array($props->component, ['View', 'NavPage', 'Dialog'], true)) {
            foreach (array_intersect($props->events ?? [], ['backProgress', 'backPress', 'dismiss']) as $name) {
                $required['navigation-events'] = $name;
            }
            foreach (array_intersect($attributes, [
                'statusBar',
                'supportedOrientations',
                'popOnBack',
                'popOnSwipe',
            ]) as $key) {
                $required['navigation-events'] = $key;
            }
        }
        foreach (array_intersect($attributes, [
            'accessible',
            'accessibilityLabel',
            'accessibilityHint',
            'accessibilityElementsHidden',
            'accessibilityRole',
            'accessibilityState',
            'accessibilityLiveRegion',
            'accessibilityDescription',
        ]) as $key) {
            $required['accessibility'] = $key;
        }
    }
    return $required;
}

function sendBytes($stream, string $bytes): void
{
    for ($offset = 0; $offset < strlen($bytes); $offset += $written) {
        $written = @fwrite($stream, substr($bytes, $offset));
        ensure($written > 0, 'Connection closed');
    }
}

final class Preview
{
    private $process = null;
    private array $pipes = [];
    private array $files = [];
    private array $pending = [];
    private ProjectWatch $watch;
    private ?object $blocked = null;
    private ?object $poll = null;
    private mixed $screen = null;

    public function __construct(
        private string $project,
    ) {
        $this->watch = new ProjectWatch($project);
    }

    public function stop(): void
    {
        $this->poll = null;
        $this->pipes = [];
        stopProcess($this->process);
    }

    private function read(): object
    {
        $line = fgets($this->pipes[1], MAX_MESSAGE + 2);
        if (!$line || strlen($line) > MAX_MESSAGE) {
            $this->stop();
            throw new RuntimeException('PHP preview worker exited or returned an oversized response');
        }
        $response = json_decode($line, flags: JSON_THROW_ON_ERROR);
        foreach ($response->snapshot->calls ?? [] as $call) {
            if ($call->method === 'Preview.plugin') {
                [$plugin, $operation] = $call->arguments;
                $this->pending[$call->id] = "$plugin.$operation";
                previewLog('INFO', "$plugin.$operation requested");
            } elseif (str_starts_with($call->method, 'Screen.')) {
                $this->pending[$call->id] = $call->method;
            }
        }
        return $response;
    }

    private function exchange(object $body): object
    {
        sendBytes($this->pipes[0], json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n");
        return $this->read();
    }

    private function start(array $files): object
    {
        $this->stop();
        $this->pending = [];
        $this->blocked = null;
        $this->process = launchProcess(
            [PHP_BINARY, __DIR__ . '/preview-worker.php', $this->project . '/app.php'],
            [['pipe', 'r'], ['pipe', 'w'], STDERR],
            $this->pipes,
            $this->project,
        );
        $result = $this->read();
        if ($this->screen !== null && !empty($result->snapshot->watchScreen)) {
            $initial = $result->snapshot->calls ?? [];
            $result = $this->exchange((object) [
                'action' => 'event',
                'event' => '__screen',
                'id' => '',
                'value' => $this->screen,
            ]);
            if ($initial && $result->ok) {
                $result->snapshot->calls = [...$initial, ...($result->snapshot->calls ?? [])];
            }
        }
        $this->files = $files;
        return $result;
    }

    private function next(object $body): object
    {
        // Hold at most one response. A different client, an intervening
        // request, or a worker change must never inherit its device calls.
        $poll = $this->poll;
        $this->poll = null;
        $recover = $body->action === 'snapshot' && $poll !== null
            && ($body->recoverPoll ?? null) === $poll->id && hrtime(true) < $poll->expires;
        $unavailable = !$this->process || !proc_get_status($this->process)['running'];
        if ($body->action !== 'event' && ($unavailable || $recover || $this->watch->due(false))) {
            $files = $this->watch->snapshot();
            if ($unavailable || $files != $this->files) {
                return $this->start($files);
            }
        }
        ensure(!$unavailable, 'Preview worker is restarting; wait for the next refresh');
        if ($this->blocked) {
            return $this->blocked;
        }
        if ($recover) {
            // Reading App::snapshot() again would lose the calls drained
            // during startup. Keep the same deadline if this reply is lost too.
            $this->poll = $poll;
            if (getenv('SURFACE_PREVIEW_TRACE') === '1') {
                previewLog('INFO', 'Recovered preview poll with pending calls');
            }
            return $poll->response;
        }
        if ($body->action === 'event' && $body->event === '__service_result') {
            $result = $body->value ?? null;
            if (is_string($result->id ?? null) && isset($this->pending[$result->id])) {
                $name = $this->pending[$result->id];
                unset($this->pending[$result->id]);
                if (($result->ok ?? false) === true) {
                    $completed =
                        str_starts_with($name, 'Screen.') || !in_array($result->value ?? null, [false, null], true);
                    previewLog('INFO', $name . ($completed ? ' completed' : ' returned no result or was declined'));
                } else {
                    previewLog('ERROR', "$name: " . ($result->error ?? 'Unknown error'));
                }
            }
        }
        $result = $this->exchange($body);
        if ($body->action === 'event' && $body->event === '__screen' && $body->id === '' && $result->ok) {
            $this->screen = $body->value ?? null;
        }
        return $result;
    }

    public function request(object $body, array $features): object
    {
        $response = $this->next($body);
        if ($response->ok && isset($response->snapshot)) {
            foreach (requirements($response->snapshot) as $feature => $api) {
                if (!in_array($feature, $features, true)) {
                    // Serializing drains queued calls. Retain this frame for a capable client.
                    $this->blocked = $response;
                    throw new RuntimeException(
                        "Update Surface Go: this app uses $api ($feature), which the connected client does not support. SDK: "
                        . SDK_VERSION
                        . '.',
                    );
                }
            }
            // Older clients omit this optional probe. A worker restart clears
            // pending IDs, so a late response cannot be retried on a new app.
            $id = $body->checkPluginResult ?? null;
            if ($body->action === 'snapshot' && is_string($id) && isset($this->pending[$id])
                && !str_starts_with($this->pending[$id], 'Screen.')) {
                $response->snapshot->pendingPluginResult = $id;
            }
            $pollId = $body->action === 'tick' ? ($body->pollId ?? null) : null;
            if (is_string($pollId) && preg_match('/^[a-f0-9]{32}$/D', $pollId) && !empty($response->snapshot->calls)) {
                $this->poll = (object) ['id' => $pollId, 'response' => $response, 'expires' => hrtime(true) + 30_000_000_000];
            }
        }
        $this->blocked = null;
        return $response;
    }
}

function handlePreview($client, string $token, Preview $preview): void
{
    stream_set_timeout($client, 3);
    $line = fgets($client, 8192);
    if (!$line || !preg_match('~^POST /preview HTTP/1\.[01]\r?\n$~D', $line)) {
        return;
    }
    $headers = [];
    $bytes = 0;
    while (($line = fgets($client, 8192)) !== "\r\n" && $line !== "\n") {
        ensure($line && ($bytes += strlen($line)) <= 65536 && str_contains($line, ':'), 'Invalid headers');
        [$name, $value] = explode(':', $line, 2);
        $headers[strtolower($name)] = trim($value);
    }
    $protocol = "Surface-Preview-Protocol: 1\r\n";
    if (!hash_equals("Bearer $token", $headers['authorization'] ?? '')) {
        sendBytes($client, "HTTP/1.0 401 Unauthorized\r\nContent-Length: 0\r\n\r\n");
        return;
    }
    if (!in_array('1', array_map('trim', explode(',', $headers['surface-preview-protocol'] ?? '1')), true)) {
        sendBytes($client, "HTTP/1.0 426 Upgrade Required\r\n{$protocol}Content-Length: 0\r\n\r\n");
        return;
    }
    try {
        $length = filter_var($headers['content-length'] ?? '', FILTER_VALIDATE_INT);
        ensure($length > 0 && $length <= MAX_MESSAGE, 'Invalid preview request length');
        $raw = stream_get_contents($client, $length);
        ensure(strlen($raw) === $length, 'Incomplete request');
        $body = json_decode($raw, flags: JSON_THROW_ON_ERROR);
        ensure(in_array($body->action ?? '', ['snapshot', 'tick', 'event'], true), 'Invalid preview action');
        ensure(
            $body->action !== 'event' || is_string($body->id ?? null) && is_string($body->event ?? null),
            'Invalid preview event',
        );
        $started = hrtime(true);
        $result = $preview->request($body, array_map('trim', explode(',', $headers['surface-preview-features'] ?? '')));
        if (getenv('SURFACE_DEVTOOLS') === '1' && ($body->action !== 'tick' || isset($result->snapshot))) {
            $action = $body->action === 'event' ? "event {$body->event} #{$body->id}" : $body->action;
            previewLog('DEV', sprintf('%s · %.1f ms · %d bytes in', $action, (hrtime(true) - $started) / 1e6, $length));
        }
        if (getenv('SURFACE_PREVIEW_TRACE') === '1') {
            previewLog('INFO', sprintf('%s response in %.3fs', $body->action, (hrtime(true) - $started) / 1e9));
        }
    } catch (Throwable $error) {
        $result = (object) ['ok' => false, 'error' => $error->getMessage()];
    }
    if (!$result->ok) {
        previewLog('ERROR', $result->error ?? 'Unknown preview error');
    }
    $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    sendBytes(
        $client,
        "HTTP/1.0 200 OK\r\n{$protocol}Surface-SDK-Version: "
        . SDK_VERSION
        . "\r\nContent-Type: application/json\r\nCache-Control: no-store\r\nContent-Length: "
        . strlen($json)
        . "\r\n\r\n"
        . $json,
    );
}

$args = options(['host', 'port'], ['inspect']);
putenv('SURFACE_DEVTOOLS=' . (isset($args['inspect']) ? '1' : '0'));
$host = $args['host'] ?? '127.0.0.1';
$port = filter_var($args['port'] ?? 8765, FILTER_VALIDATE_INT);
ensure($port !== false && $port >= 0 && $port <= 65535, 'Invalid port');
$project = realpath($args[0] ?? '.');
ensure($project && is_file("$project/app.php"), 'Surface Go requires a native project containing app.php');
$autoload = is_file(__DIR__ . '/sdk/autoload.php')
    ? '/sdk/autoload.php'
    : '/Surface.app/Contents/Resources/sdk/autoload.php';
putenv('SURFACE_AUTOLOAD=' . __DIR__ . $autoload);
putenv('SURFACE_PREVIEW_HOST=1');
$token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$server = stream_socket_server("tcp://$host:$port");
$port = substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
$url = "http://$host:$port";
echo "Surface Go: $url\nPairing token: $token\n";
$uri = 'surfacego://connect?' . http_build_query(['server' => $url, 'token' => $token]);
$qrencode = null;
if (PHP_OS_FAMILY !== 'Windows') {
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
        $candidate = "$dir/qrencode";
        if (str_starts_with($dir, '/') && is_file($candidate) && is_executable($candidate)) {
            $qrencode = $candidate;
            break;
        }
    }
}
if ($qrencode !== null) {
    run([$qrencode, '-t', 'ANSIUTF8', '-m', '2', $uri]);
} else {
    echo "Pairing URI: $uri\n";
}
echo
    $host === '127.0.0.1'
        ? "Android USB: adb reverse tcp:$port tcp:$port\n"
        : "Use only a trusted development network. Preview traffic is not encrypted.\n";
$state = temporary(sys_get_temp_dir(), 'surface-go-');
putenv("SURFACE_RELOAD_STATE_FILE=$state/signals.json");
$preview = new Preview($project);
$running = true;
onInterrupt(static function () use (&$running): void {
    $running = false;
});
try {
    while ($running) {
        $client = @stream_socket_accept($server, 1);
        if ($client) {
            try {
                handlePreview($client, $token, $preview);
            } catch (Throwable $error) {
                previewLog('ERROR', $error->getMessage());
            } finally {
                // A newly launched worker can inherit the accepted socket.
                // Signal EOF even while its copy of the descriptor is open.
                @stream_socket_shutdown($client, STREAM_SHUT_WR);
                fclose($client);
            }
        }
    }
} finally {
    fclose($server);
    $preview->stop();
    removeTree($state);
}
