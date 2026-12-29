<?php

declare(strict_types=1);

use Surface\Archive\Archive;
use Surface\WebSocket\WebSocket;

function probeArchive(string $root, int $pass): string
{
    $dir = realpath($root);
    if (!$dir || !extension_loaded('zip') || !extension_loaded('zlib')) {
        throw new RuntimeException('Missing ZIP support or data directory');
    }
    $path = "$dir/probe-$pass.zip";
    $source = "$dir/source-$pass.bin";
    $out = "$dir/extracted-$pass";
    $data = str_repeat("ZIP $pass\0東京\n", 512);
    if (file_put_contents($source, $data) !== strlen($data)) {
        throw new RuntimeException('Cannot create archive input');
    }
    $archive = new Archive();
    try {
        $archive->create($path, ['data/test.bin' => $source]);
        $entries = $archive->entries($path);
        if (count($entries) !== 1 || $entries[0]['name'] !== 'data/test.bin'
            || $entries[0]['size'] !== strlen($data) || filesize($path) >= strlen($data)) {
            throw new RuntimeException('Incorrect ZIP directory or compression');
        }
        $archive->extract($path, $out);
        if (file_get_contents("$out/data/test.bin") !== $data) {
            throw new RuntimeException('Incorrect ZIP payload');
        }
        return hash_file('sha256', "$out/data/test.bin");
    } finally {
        if (is_file("$out/data/test.bin")) {
            unlink("$out/data/test.bin");
            rmdir("$out/data");
            rmdir($out);
        }
        if (is_file($path)) {
            unlink($path);
        }
        unlink($source);
    }
}

function probeEvent(WebSocket $socket): array
{
    $deadline = hrtime(true) + 5_000_000_000;
    do {
        $event = $socket->poll();
        if ($event !== null) {
            return $event;
        }
        usleep(1000);
    } while (hrtime(true) < $deadline);
    throw new RuntimeException('Loopback WSS event timed out');
}

function exerciseExtensions(string $data, int $pass): array
{
    $digest = probeArchive($data, $pass);
    if (!extension_loaded('openssl') || !extension_loaded('filter')) {
        throw new RuntimeException('Missing TLS or Filter');
    }
    $original = getenv('SSL_CERT_FILE');
    if (PHP_SAPI !== 'cli' && (!$original || hash_file('sha256', $original)
        !== 'e356a5219f234da64b8589947e3a6f1ed9fc0906358c8d354d804bf3c0ff2f12')) {
        throw new RuntimeException('Wrong mobile CA bundle');
    }
    $url = "wss://127.0.0.1:18766/phase-$pass";
    $client = WebSocket::connect($url, 4);
    try {
        probeEvent($client);
        throw new RuntimeException('Untrusted server accepted');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'WebSocket TLS negotiation or certificate verification failed.' || !$client->isClosed()) {
            throw $error;
        }
    } finally {
        $client->abort();
    }
    // Only the disposable probe trusts the test CA, for one connection.
    try {
        $root = __DIR__ . '/probe-ca.txt';
        if (!is_readable($root) || !($anchor = openssl_x509_parse(file_get_contents($root)))
            || !putenv("SSL_CERT_FILE=$root") || getenv('SSL_CERT_FILE') !== $root) {
            throw new RuntimeException('Cannot select test trust root');
        }
        if ($anchor['validFrom_time_t'] > time() || $anchor['validTo_time_t'] <= time()) {
            throw new RuntimeException('Test root outside validity period');
        }
        error_clear_last();
        $client = WebSocket::connect($url, 4);
        if (probeEvent($client) !== ['type' => 'open'] || !$client->isOpen() || !$client->canSend()) {
            throw new RuntimeException('WSS handshake failed');
        }
        $client->sendText("mobile-$pass");
        $reply = probeEvent($client);
        if ($reply !== ['type' => 'text', 'data' => "echo:mobile-$pass"]) {
            throw new RuntimeException('Unexpected WSS response');
        }
        $client->close();
        if (probeEvent($client) !== ['type' => 'close', 'code' => 1000, 'reason' => ''] || !$client->isClosed()) {
            throw new RuntimeException('Unclean WSS shutdown');
        }
        return ['zip' => true, 'openssl' => true, 'archive' => $digest, 'websocket' => $reply['data'], 'untrusted' => true];
    } catch (Throwable $error) {
        $reason = error_get_last()['message'] ?? 'no stream warning';
        throw new RuntimeException($error->getMessage() . ' ' . $reason . ' UTC: ' . gmdate('c'), previous: $error);
    } finally {
        $client->abort();
        if (!putenv($original === false ? 'SSL_CERT_FILE' : "SSL_CERT_FILE=$original")) {
            throw new RuntimeException('Cannot restore TLS configuration');
        }
    }
}
