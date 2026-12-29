<?php

declare(strict_types=1);

require __DIR__ . '/../../scripts/cli.php';

// The disposable client only sends short masked frames.
function readWire($peer, int $length): string
{
    $result = '';
    while (strlen($result) < $length) {
        $bytes = fread($peer, $length - strlen($result));
        ensure(is_string($bytes) && $bytes !== '', 'Incomplete WSS frame');
        $result .= $bytes;
    }
    return $result;
}

function readMasked($peer, int $opcode, string $expected): void
{
    ensure(readWire($peer, 2) === pack('CC', 128 | $opcode, 128 | strlen($expected)), 'Wrong WSS frame header');
    $mask = readWire($peer, 4);
    $payload = readWire($peer, strlen($expected));
    for ($i = 0; $i < strlen($payload); $i++) {
        $payload[$i] = $payload[$i] ^ $mask[$i % 4];
    }
    ensure($payload === $expected, 'Wrong WSS frame payload');
}

[, $work, $ready] = $argv;
$context = stream_context_create(['ssl' => ['local_cert' => "$work/leaf.crt", 'local_pk' => "$work/leaf.key"]]);
$server = stream_socket_server('tcp://127.0.0.1:18766', $code, $reason, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
ensure($server !== false, "Cannot start WSS fixture: $reason");
touch($ready);
foreach ([1, 2] as $pass) {
    foreach (['reject', 'timeout', 'exchange', 'abort'] as $scenario) {
        $peer = stream_socket_accept($server, 1200);
        ensure($peer !== false && stream_set_timeout($peer, 8), 'Missing WSS connection');
        try {
            error_clear_last();
            $tls = @stream_socket_enable_crypto($peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
            if ($scenario === 'reject') {
                ensure(!$tls || !@fread($peer, 1), 'Received application data before trust was established');
                continue;
            }
            ensure($tls === true, 'Missing trusted WSS handshake: ' . (error_get_last()['message'] ?? 'no stream warning'));
            $request = '';
            while (!str_contains($request, "\r\n\r\n")) {
                $line = fgets($peer, 1024);
                ensure($line !== false && strlen($request) < 4096, 'Missing upgrade request');
                $request .= $line;
            }
            ensure(str_starts_with($request, "GET /phase-$pass HTTP/1.1\r\nHost: 127.0.0.1:18766\r\n")
                && preg_match('/^Sec-WebSocket-Key: (\S+)\r$/m', $request, $match) === 1, 'Wrong upgrade request');
            if ($scenario === 'timeout') {
                ensure(@fread($peer, 1) === '' && feof($peer) && !stream_get_meta_data($peer)['timed_out'],
                    'Client did not close after timeout');
                continue;
            }
            $accept = base64_encode(sha1($match[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            fwrite($peer, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                . "Sec-WebSocket-Accept: $accept\r\n\r\n");
            if ($scenario === 'abort') {
                ensure(@fread($peer, 1) === '' && feof($peer) && !stream_get_meta_data($peer)['timed_out'],
                    'Client did not abort immediately');
                continue;
            }
            readMasked($peer, 1, "mobile-$pass");
            $reply = "echo:mobile-$pass";
            fwrite($peer, "\x81" . chr(strlen($reply)) . $reply);
            $binary = "\0\xff$pass";
            readMasked($peer, 2, $binary);
            fwrite($peer, "\x82\x03" . strrev($binary));
            readMasked($peer, 9, "ping-$pass");
            fwrite($peer, "\x89\x04peer");
            readMasked($peer, 10, 'peer');
            fwrite($peer, "\x8a\x06ping-$pass");
            readMasked($peer, 8, pack('n', 1000));
            fwrite($peer, "\x88\x02" . pack('n', 1000));
        } finally {
            fclose($peer);
        }
    }
    echo "WSS phase $pass: trust rejection, TLS, HTTP upgrade, masked text and close verified\n";
    echo "Extra phase $pass: upgrade timeout, retry, binary, ping/pong in both directions and abort verified\n";
}
