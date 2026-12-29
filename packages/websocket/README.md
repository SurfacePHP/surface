# surfacephp/websocket

RFC 6455 client for SurfacePHP. Install from a Composer path repository or the
offline catalog. Requires PHP 8.4+, `ext-filter`, `ext-openssl` and the Surface
SDK. Uses PHP streams; no native plugin build or extra Composer client is needed.

The stock Android and iOS native PHP profiles in SDK 1.0.0-rc.3 omit OpenSSL.
Deploy this version only to runtimes that provide both required extensions.
Check the target runtime separately from the PHP executable running Composer.

```php
use Surface\WebSocket\WebSocket;

$socket = WebSocket::connect('wss://example.org/events', timeout: 10, maxMessageBytes: 65536);

// Call this callback regularly from your application's scheduler.
$tick = static function () use ($socket): void {
    try {
        $event = $socket->poll();
        switch ($event['type'] ?? null) {
            case 'open':
                $socket->sendText('subscribe');
                break;
            case 'text':
                echo $event['data'];
                $socket->close(1000, 'Received');
                break;
            case 'close':
                echo $event['reason'];
                break;
        }
    } catch (RuntimeException $error) {
        error_log($error->getMessage());
    }
};
```

Replace the example endpoint and subscription with your server's protocol.
Keep the socket and callback alive until `isClosed()` returns true. The package
does not register an SDK timer. Use a periodic callback or a worker; avoid a
busy loop on the UI thread. TCP connect is asynchronous, TLS and I/O use a
nonblocking stream. PHP may still resolve DNS synchronously in `connect()`;
use a worker if a delay there is unacceptable.

- `poll()` advances the handshake, reads/writes up to 16 KiB per direction,
  and processes at most one frame. It returns `null` or an array with `type`:
  `open`, `text`, `binary`, `pong` or `close`. Text, binary and pong carry
  `data` as a PHP string. Close carries `code` (nullable) and `reason`.
  Incoming ping is answered automatically. Fragmented messages are reassembled.
- Call `sendText()`, `sendBinary()` or `ping()` only when `canSend()` is true.
  Each queues one masked frame for subsequent polls. A busy or unopened
  socket throws `LogicException`. Invalid input throws `InvalidArgumentException`.
  Text and close reasons must be UTF-8. Ping is limited to 125 bytes.
- `close(1000, 'Done')` starts the close handshake (reason up to 123 bytes).
  Continue polling for the peer's close. During connection setup `close()`
  cancels the attempt. `abort()` releases the stream immediately. Transport,
  protocol and timeout errors throw `RuntimeException`; a failed poll closes
  the socket. Create a fresh client to reconnect.

## Limits

Use trusted, encoded `wss://` destinations (8 KiB URL limit). TLS 1.2/1.3
requires a trusted CA store and validates the peer certificate and hostname.
`ws://` sends plaintext. Credentials in URLs, fragments, custom headers,
redirects, proxies, subprotocols and compression are unsupported. The host
must allow outbound TCP. In preview, the connection originates where PHP runs.

Upgrade response headers are limited to 16 KiB. Messages default to 1 MiB
in each direction (configurable from 1 byte to 16 MiB), with at most 1024
incoming fragments per message. The timeout (default 10 seconds, positive
up to 300) applies separately to opening, each pending write, receiving a
partial frame or fragmented message, and closing. Deadlines are checked on
`poll()`. Idle open connections have no timer; use `ping()` and track pong
events in your application if you need a heartbeat.

From the SDK checkout after `composer install`, run
`php packages/websocket/tests/api.php`. The test uses an ephemeral loopback
server and checks TLS settings without contacting an external service.
