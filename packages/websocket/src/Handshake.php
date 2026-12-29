<?php

declare(strict_types=1);

namespace Surface\WebSocket;

use InvalidArgumentException;
use RuntimeException;

/** @internal One HTTP/1.1 upgrade attempt. */
final readonly class Handshake
{
    public string $address;
    public array $context;
    public string $request;
    private string $accept;

    public function __construct(#[\SensitiveParameter] string $url)
    {
        if (strlen($url) > 8192 || preg_match('/[^\x21-\x7e]|[#\\\\]|%(?![a-f0-9]{2})/i', $url)
            || !preg_match('~\A(wss?)://(\[[a-f0-9:.]+\]|[a-z0-9.-]+)(?::([0-9]{1,5}))?([/?].*)?\z~i', $url, $parts)) {
            throw new InvalidArgumentException('Expected an encoded ws:// or wss:// URL without credentials or fragment.');
        }
        $secure = strtolower($parts[1]) === 'wss';
        $host = $parts[2];
        $name = trim($host, '[]');
        $default = $secure ? 443 : 80;
        $port = ($parts[3] ?? '') === '' ? $default : (int) $parts[3];
        $valid = $host[0] === '['
            ? filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
            : filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
        if ($valid === false || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Invalid WebSocket host or port.');
        }

        $this->address = "tcp://$host:$port";
        $this->context = $secure ? ['ssl' => [
            'peer_name' => $name,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'disable_compression' => true,
        ]] : [];

        $target = $parts[4] ?? '/';
        if ($target[0] === '?') {
            $target = '/' . $target;
        }
        $authority = $port === $default ? $host : "$host:$port";
        $key = base64_encode(random_bytes(16));
        $this->accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        $this->request = "GET $target HTTP/1.1\r\nHost: $authority\r\n"
            . "Upgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n";
    }

    public function complete(string &$input): bool
    {
        $end = strpos($input, "\r\n\r\n");
        if (($end === false ? strlen($input) : $end + 4) > 16384) {
            throw new RuntimeException('WebSocket response headers exceed 16 KiB.');
        }
        if ($end === false) {
            return false;
        }
        $lines = explode("\r\n", substr($input, 0, $end));
        if (!preg_match('/\AHTTP\/1\.1 101(?: [\x20-\x7e]*)?\z/', array_shift($lines))) {
            throw new RuntimeException('WebSocket upgrade rejected.');
        }
        $headers = [];
        foreach ($lines as $line) {
            if (!preg_match('/\A([a-z0-9!#$%&\'*+.^_`|~-]+):([\t\x20-\x7e\x80-\xff]*)\z/i', $line, $parts)) {
                throw new RuntimeException('Malformed WebSocket response header.');
            }
            $headers[strtolower($parts[1])][] = trim($parts[2], " \t");
        }
        $connection = strtolower(implode(',', $headers['connection'] ?? []));
        if (!in_array('upgrade', array_map('trim', explode(',', $connection)), true)
            || strtolower(implode(',', $headers['upgrade'] ?? [])) !== 'websocket'
            || ($headers['sec-websocket-accept'] ?? []) !== [$this->accept]
            || isset($headers['sec-websocket-protocol']) || isset($headers['sec-websocket-extensions'])) {
            throw new RuntimeException('Invalid WebSocket upgrade response.');
        }
        // A server can send its first frame in the same TCP segment.
        $input = substr($input, $end + 4);
        return true;
    }
}
