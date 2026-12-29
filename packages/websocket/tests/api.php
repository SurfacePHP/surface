<?php

declare(strict_types=1);

use Surface\WebSocket\Frames;
use Surface\WebSocket\Handshake;
use Surface\WebSocket\WebSocket;

$loader = require dirname(__DIR__, 3) . '/vendor/autoload.php';
$loader->addPsr4('Surface\\WebSocket\\', dirname(__DIR__) . '/src');
require dirname(__DIR__, 3) . '/tests/support.php';

function rejects(string $class, Closure $operation, ?int $code = null): void
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error instanceof $class && ($code === null || $code === $error->getCode())) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Missing expected $class");
}

function response(string $request): string
{
    ensure(preg_match('/^Sec-WebSocket-Key: (\S+)\r$/m', $request, $match) === 1, 'Missing handshake key');
    ensure(strlen(base64_decode($match[1], true)) === 16, 'Bad handshake nonce');
    $accept = base64_encode(sha1($match[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
    return "HTTP/1.1 101 Switching Protocols\r\nUpgrade: WebSocket\r\nConnection: keep-alive, Upgrade\r\n"
        . "Sec-WebSocket-Accept: $accept\r\n\r\n";
}

function nextEvent(WebSocket $socket): array
{
    return until($socket->poll(...), 'WebSocket event', 3, 1000);
}

function openPair($listener, string $initial = '', int $limit = 1048576): array
{
    $host = stream_socket_get_name($listener, false);
    $socket = WebSocket::connect("ws://$host/events?room=a%20b", maxMessageBytes: $limit);
    rejects(LogicException::class, fn() => $socket->sendText('early'));
    $peer = stream_socket_accept($listener, 3);
    ensure($peer !== false && stream_set_blocking($peer, false), 'Cannot accept local client');
    $request = '';
    until(static function () use ($socket, $peer, &$request): bool {
        ensure($socket->poll() === null, 'Opened before response');
        $request .= fread($peer, 8192);
        return str_contains($request, "\r\n\r\n");
    }, 'upgrade request', 3, 1000);
    ensure(str_starts_with($request, "GET /events?room=a%20b HTTP/1.1\r\nHost: $host\r\n"), 'Wrong request target');
    ensure(str_contains($request, "Sec-WebSocket-Version: 13\r\n"), 'Wrong version');
    $reply = response($request);
    fwrite($peer, substr($reply, 0, -2));
    ensure($socket->poll() === null, 'Incomplete headers accepted');
    fwrite($peer, "\r\n" . $initial);
    ensure(nextEvent($socket) === ['type' => 'open'] && $socket->canSend(), 'Missing open event');
    return [$socket, $peer];
}

function checkClientFrame(WebSocket $socket, $peer, int $opcode, string $expected): void
{
    $length = strlen($expected);
    $header = chr(128 + $opcode) . match (true) {
        $length < 126 => chr(128 + $length),
        $length <= 65535 => "\xfe" . pack('n', $length),
        default => "\xff" . pack('NN', 0, $length),
    };
    $wire = '';
    until(static function () use ($socket, $peer, $length, $header, &$wire): bool {
        ensure($socket->poll() === null, 'Unexpected event while writing');
        $wire .= fread($peer, 16384);
        return strlen($wire) >= strlen($header) + 4 + $length;
    }, 'masked client frame', 3, 1000);
    ensure(str_starts_with($wire, $header), 'Invalid client header or missing mask');
    $key = substr($wire, strlen($header), 4);
    $data = substr($wire, strlen($header) + 4);
    for ($i = 0; $i < strlen($data); ++$i) {
        $data[$i] = $data[$i] ^ $key[$i % 4];
    }
    ensure($data === $expected, 'Wrong client frame payload');
}

foreach (['http://host', 'ws://', 'ws://a@host', 'ws://host#', 'ws://[x]', 'ws://host:0', 'ws://host:65536',
    'ws://host/%zz', 'ws://host/\\x', "ws://host/\r\nX: 1", 'ws://host/' . str_repeat('a', 8192)] as $url) {
    rejects(InvalidArgumentException::class, fn() => new Handshake($url));
}
foreach ([0, -1, NAN, INF, 301] as $timeout) {
    rejects(InvalidArgumentException::class, fn() => WebSocket::connect('ws://127.0.0.1', $timeout));
}
foreach ([0, 16777217] as $limit) {
    rejects(InvalidArgumentException::class, fn() => WebSocket::connect('ws://127.0.0.1', maxMessageBytes: $limit));
}
$tls = new Handshake('wss://example.org?channel=7');
$ssl = $tls->context['ssl'];
ensure($tls->address === 'tcp://example.org:443' && $ssl['peer_name'] === 'example.org'
    && $ssl['verify_peer'] && $ssl['verify_peer_name'] && !$ssl['allow_self_signed'], 'Unsafe TLS settings');
ensure(str_starts_with($tls->request, "GET /?channel=7 HTTP/1.1\r\nHost: example.org\r\n"), 'Query lost');
ensure((new Handshake('ws://[::1]'))->address === 'tcp://[::1]:80', 'IPv6 address lost');
$valid = response($tls->request);
foreach (['101' => '200', 'Upgrade: WebSocket' => 'Upgrade: h2', 'keep-alive, Upgrade' => 'keep-alive',
    'Accept: ' => 'Accept: wrong-'] as $from => $to) {
    $invalid = str_replace((string) $from, $to, $valid);
    rejects(RuntimeException::class, fn() => $tls->complete($invalid));
}
foreach (['Sec-WebSocket-Accept: extra', 'Sec-WebSocket-Extensions: deflate', 'Sec-WebSocket-Protocol: unknown',
    ' malformed'] as $extra) {
    $invalid = substr($valid, 0, -2) . "$extra\r\n\r\n";
    rejects(RuntimeException::class, fn() => $tls->complete($invalid));
}
$invalid = str_repeat('a', 16385);
rejects(RuntimeException::class, fn() => $tls->complete($invalid));

foreach (["\xc1\x00", "\x83\x00", "\x80\x00", "\x81\x80", "\x09\x00", "\x89\x7e", "\x88\x01a",
    "\x88\x02\x03\xed", "\x82\x7e\x00\x01", "\x82\x7f" . pack('NN', 0, 65535), "\x82\x7f\x80" . str_repeat("\0", 7)] as $wire) {
    rejects(RuntimeException::class, fn() => (new Frames(65536))->take($wire), 1002);
}
foreach (["\x81\x01\xff", "\x88\x03\x03\xe8\xff"] as $wire) {
    rejects(RuntimeException::class, fn() => (new Frames(10))->take($wire), 1007);
}
$wire = "\x82\x7f" . pack('NN', 1, 0);
rejects(RuntimeException::class, fn() => (new Frames(65536))->take($wire), 1009);
$frames = new Frames(65536);
foreach ([126, 65536] as $length) {
    $data = str_repeat("\xff", $length);
    $wire = $length === 126 ? "\x82\x7e\x00" : "\x82\x7f" . pack('NN', 0, $length);
    ensure($frames->take($wire) === null, 'Incomplete frame accepted');
    $wire .= ($length === 126 ? "\x7e" : '') . $data;
    ensure($frames->take($wire) === ['type' => 'binary', 'data' => $data] && $wire === '', 'Extended length');
}

// A single process drives both ends. Only the ephemeral loopback listener is used.
$listener = stream_socket_server('tcp://127.0.0.1:0');
ensure($listener !== false, 'Cannot create loopback listener');
[$socket, $peer] = openPair($listener, "\x01\x01\xd0\x89\x01!\x80\x01\xaf\x82\x02\x00\xff");
ensure(nextEvent($socket) === ['type' => 'text', 'data' => 'Я'], 'Split UTF-8 or interleaved ping failed');
ensure(nextEvent($socket) === ['type' => 'binary', 'data' => "\0\xff"], 'Binary message lost');
checkClientFrame($socket, $peer, 10, '!');
rejects(InvalidArgumentException::class, fn() => $socket->sendText("\xff"));
rejects(InvalidArgumentException::class, fn() => $socket->ping(str_repeat('!', 126)));
rejects(InvalidArgumentException::class, fn() => $socket->close(1006));
rejects(InvalidArgumentException::class, fn() => $socket->close(1000, str_repeat('x', 124)));
$socket->sendText('hello');
rejects(LogicException::class, fn() => $socket->sendText('overrun'));
checkClientFrame($socket, $peer, 1, 'hello');
foreach ([0, 125, 126, 65535, 65536] as $length) {
    $data = str_repeat("\xab", $length);
    $socket->sendBinary($data);
    checkClientFrame($socket, $peer, 2, $data);
}
$socket->ping('ok');
checkClientFrame($socket, $peer, 9, 'ok');
fwrite($peer, "\x8a\x02ok");
ensure(nextEvent($socket) === ['type' => 'pong', 'data' => 'ok'], 'Missing pong');
$socket->close(1000, 'bye');
$socket->close();
ensure(!$socket->isOpen() && !$socket->isClosed(), 'Missing closing state');
checkClientFrame($socket, $peer, 8, "\x03\xe8bye");
fwrite($peer, "\x88\x05\x03\xe8bye");
ensure(nextEvent($socket) === ['type' => 'close', 'code' => 1000, 'reason' => 'bye'], 'Wrong close status');
ensure($socket->isClosed() && $socket->poll() === null, 'Close not terminal');
fclose($peer);

[$socket, $peer] = openPair($listener, "\x88\x00");
ensure(nextEvent($socket) === ['type' => 'close', 'code' => null, 'reason' => ''], 'Server close lost');
checkClientFrame($socket, $peer, 8, '');
fclose($peer);

[$socket, $peer] = openPair($listener, "\x01\x02ab\x80\x02", 3);
rejects(InvalidArgumentException::class, fn() => $socket->sendBinary('abcd'));
rejects(RuntimeException::class, fn() => nextEvent($socket), 1009);
ensure($socket->isClosed(), 'Oversized fragmented message did not terminate connection');
checkClientFrame($socket, $peer, 8, pack('n', 1009));
fclose($peer);

[$socket, $peer] = openPair($listener);
fclose($peer);
rejects(RuntimeException::class, fn() => nextEvent($socket));
ensure($socket->isClosed(), 'Unexpected EOF ignored');

$address = stream_socket_get_name($listener, false);
$socket = WebSocket::connect("wss://$address");
$peer = stream_socket_accept($listener, 3);
ensure($peer !== false, 'Cannot accept TLS client');
fwrite($peer, "HTTP/1.1 400 Plaintext\r\n\r\n");
rejects(RuntimeException::class, fn() => nextEvent($socket));
ensure($socket->isClosed(), 'TLS client accepted plaintext');
fclose($peer);

$socket = WebSocket::connect("ws://$address", timeout: 0.001);
usleep(10000);
rejects(RuntimeException::class, $socket->poll(...));
ensure($socket->isClosed(), 'Upgrade timeout ignored');
fclose($listener);
echo "WebSocket: upgrade, framing, limits, ping/pong, close, EOF and timeout passed on loopback\n";
