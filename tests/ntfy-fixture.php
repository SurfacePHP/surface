<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';

function notificationCertificate(): void
{
    $openssl = static fn(...$args) => testProcess(['openssl', ...$args], 15);
    $openssl(
        'req',
        '-x509',
        '-newkey',
        'rsa:2048',
        '-noenc',
        '-sha256',
        '-days',
        '1',
        '-subj',
        '/CN=Private test authority',
        '-keyout',
        'ca.key',
        '-out',
        'ca.pem',
        '-addext',
        'basicConstraints=critical,CA:TRUE',
        '-addext',
        'keyUsage=critical,keyCertSign,cRLSign',
        '-addext',
        'subjectKeyIdentifier=hash',
    );
    $openssl(
        'req',
        '-newkey',
        'rsa:2048',
        '-noenc',
        '-sha256',
        '-subj',
        '/CN=127.0.0.1',
        '-keyout',
        'host.key',
        '-out',
        'host.csr',
    );
    file_put_contents(
        'ext',
        "subjectAltName=IP:127.0.0.1\nbasicConstraints=critical,CA:FALSE\n"
        . "keyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n"
        . "subjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n",
    );
    $openssl(
        'x509',
        '-req',
        '-in',
        'host.csr',
        '-CA',
        'ca.pem',
        '-CAkey',
        'ca.key',
        '-CAcreateserial',
        '-out',
        'host.pem',
        '-extfile',
        'ext',
        '-sha256',
        '-days',
        '1',
    );
}

function notificationClose($client, string $marker): void
{
    stream_set_timeout($client, 15);
    try {
        $read = fread($client, 1);
    } catch (RuntimeException $error) {
        if (!feof($client)) {
            throw $error;
        }
        $read = false;
    }
    if (($read === '' || $read === false) && !stream_get_meta_data($client)['timed_out'] && feof($client)) {
        touch($marker);
    }
}

function notificationRequest($client, int &$attempt, #[SensitiveParameter] string $token): void
{
    stream_set_timeout($client, 4);
    try {
        if (stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
            return;
        }
        $request = fgets($client, 2048);
    } catch (RuntimeException) {
        // The negative TLS case closes before sending HTTP headers.
        return;
    }
    if (!$request || !preg_match('~^GET (\S+) HTTP/1\.[01]\r?\n$~D', $request, $match)) {
        return;
    }
    $auth = [];
    for ($count = 0; $count < 64; ++$count) {
        $line = fgets($client, 4096);
        ensure($line !== false && str_ends_with($line, "\n"), 'Bad request header');
        if (trim($line) === '') {
            break;
        }
        if (stripos($line, 'Authorization:') === 0) {
            $auth[] = trim(substr($line, 14));
        }
    }
    ++$attempt;
    $authorized = $auth === ["Bearer $token"];
    $expectedPath = $match[1] === '/test-room/json' . ($attempt <= 6 ? '' : '?since=one');
    file_put_contents(
        'requests.jsonl',
        json_encode(compact('attempt', 'authorized', 'expectedPath'), JSON_THROW_ON_ERROR) . "\n",
        FILE_APPEND,
    );
    if (!$authorized || !$expectedPath || $attempt === 3) {
        fwrite($client, "HTTP/1.0 403 Forbidden\r\nConnection: close\r\n\r\n");
        return;
    }
    if ($attempt === 2) {
        fwrite($client, "HTTP/1.0 302 Found\r\nLocation: /forbidden\r\nConnection: close\r\n\r\n");
        return;
    }
    fwrite($client, "HTTP/1.0 200 OK\r\nContent-Type: application/x-ndjson\r\nConnection: close\r\n\r\n");
    if ($attempt === 1 || $attempt === 5) {
        touch("waiting-$attempt");
        notificationClose($client, "cancelled-$attempt");
        return;
    }
    $send = static fn($record) => fwrite($client, json_encode($record, JSON_THROW_ON_ERROR) . "\n");
    $first = ['event' => 'message', 'topic' => 'test-room', 'message' => 'Test Ω', 'id' => 'one'];
    if ($attempt === 4) {
        $send(['id' => 'early'] + $first);
        return;
    }
    $send(['event' => 'open', 'topic' => 'test-room']);
    if ($attempt === 6) {
        fwrite($client, "not-json\n");
        $send(['id' => 'foreign', 'topic' => 'unrelated'] + $first);
        $send(['id' => 'invalid!'] + $first);
        $send($first);
        $send($first);
        $line = str_repeat('x', 65537) . "\n";
        while ($line !== '') {
            $sent = fwrite($client, $line);
            ensure($sent > 0, 'Short notification write');
            $line = substr($line, $sent);
        }
    } elseif ($attempt === 7) {
        $send($first);
        $send(['id' => 'two', 'message' => 'After reconnect'] + $first);
        notificationClose($client, 'closed');
    }
}

umask(0077);
$home = getenv('HOME');
$token = getenv('SURFACE_NTFY_TOKEN');
ensure(
    $home === getcwd() && is_file('fixture') && preg_match('/^[a-f0-9]{64}$/D', $token),
    'Expected a temporary notification fixture',
);
foreach (['ca.key', 'ca.pem', 'ca.srl', 'host.key', 'host.csr', 'host.pem', 'ext', 'port', 'requests.jsonl'] as $name) {
    ensure(!file_exists($name) && !is_link($name), 'Expected a fresh test home');
}
notificationCertificate();
$context = stream_context_create(['ssl' => ['local_cert' => "$home/host.pem", 'local_pk' => "$home/host.key"]]);
$server = stream_socket_server(
    'tcp://127.0.0.1:0',
    $errno,
    $message,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $context,
);
ensure(is_resource($server), 'Cannot start local notification fixture');
$attempt = 0;
$deadline = hrtime(true) + 75e9;
file_put_contents('port', explode(':', stream_socket_get_name($server, false))[1]);
while (hrtime(true) < $deadline && !is_file('closed')) {
    $read = [$server];
    $write = $except = null;
    if (stream_select($read, $write, $except, 1) === 0) {
        continue;
    }
    $client = stream_socket_accept($server, 1);
    if ($client) {
        try {
            notificationRequest($client, $attempt, $token);
        } finally {
            fclose($client);
        }
    }
}
fclose($server);
