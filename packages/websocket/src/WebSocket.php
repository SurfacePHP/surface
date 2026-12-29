<?php

declare(strict_types=1);

namespace Surface\WebSocket;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

final class WebSocket
{
    private const CHUNK = 16384;

    /** @var resource|null */
    private $stream = null;
    private string $state = 'connecting';
    private ?Handshake $handshake;
    private Frames $frames;
    private string $input = '';
    private string $output = '';
    private int $offset = 0;
    private string $control = '';
    private ?string $peerClose = null;
    private float $deadline;
    private float $readDeadline = INF;
    private float $writeDeadline = INF;

    private function __clone() {}

    public static function connect(
        #[\SensitiveParameter] string $url,
        float $timeout = 10.0,
        int $maxMessageBytes = 1048576,
    ): self {
        if (!is_finite($timeout) || $timeout <= 0 || $timeout > 300
            || $maxMessageBytes < 1 || $maxMessageBytes > 16777216) {
            throw new InvalidArgumentException('Expected timeout in (0, 300] seconds and message limit of 1–16777216 bytes.');
        }
        return new self(new Handshake($url), $timeout, $maxMessageBytes);
    }

    private function __construct(
        Handshake $handshake,
        private readonly float $timeout,
        private readonly int $maxMessageBytes,
    ) {
        $this->deadline = $this->expires();
        $this->handshake = $handshake;
        $this->frames = new Frames($maxMessageBytes);
        $stream = @stream_socket_client(
            $handshake->address,
            timeout: $timeout,
            flags: STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            context: stream_context_create($handshake->context),
        );
        if ($stream === false || !stream_set_blocking($stream, false)) {
            throw new RuntimeException('Cannot start WebSocket connection.');
        }
        $this->stream = $stream;
    }

    public function isOpen(): bool
    {
        return $this->state === 'open';
    }

    public function isClosed(): bool
    {
        return $this->state === 'closed';
    }

    public function canSend(): bool
    {
        return $this->isOpen() && $this->output === '';
    }

    public function sendText(string $text): void
    {
        $this->send(1, $text);
    }

    public function sendBinary(string $bytes): void
    {
        $this->send(2, $bytes);
    }

    public function ping(string $data = ''): void
    {
        $this->send(9, $data);
    }

    private function send(int $opcode, string $data): void
    {
        if (!$this->canSend()) {
            throw new LogicException('Wait for an open, writable WebSocket before sending.');
        }
        if (strlen($data) > ($opcode === 9 ? 125 : $this->maxMessageBytes)
            || ($opcode === 1 && !preg_match('//u', $data))) {
            throw new InvalidArgumentException('WebSocket payload too large or text is not valid UTF-8.');
        }
        $this->queue(Frames::encode($opcode, $data));
    }

    /** Start closing; keep polling until closed. Cancels an unfinished connection. */
    public function close(int $code = 1000, string $reason = ''): void
    {
        if (!Frames::validCode($code) || strlen($reason) > 123 || !preg_match('//u', $reason)) {
            throw new InvalidArgumentException('Invalid WebSocket close code or UTF-8 reason.');
        }
        if ($this->isOpen()) {
            $this->startClose(pack('n', $code) . $reason);
        } elseif ($this->handshake !== null) {
            $this->abort();
        }
    }

    private function startClose(string $payload): void
    {
        $this->state = 'closing';
        $this->deadline = $this->expires();
        $this->queue(Frames::encode(8, $payload));
    }

    /** Release immediately, without waiting for the peer. */
    public function abort(): void
    {
        $this->state = 'closed';
        if (is_resource($this->stream)) {
            @fclose($this->stream);
        }
        $this->stream = $this->handshake = null;
        $this->input = $this->output = $this->control = '';
        $this->frames = new Frames($this->maxMessageBytes);
    }

    /**
     * Advance the connection without waiting for readiness. Delivers at most one event.
     * @return array{type:'open'}|array{type:'text'|'binary'|'pong', data:string}|array{type:'close', code:?int, reason:string}|null
     */
    public function poll(): ?array
    {
        if ($this->isClosed()) {
            return null;
        }
        try {
            if (hrtime(true) / 1e9 >= min($this->deadline, $this->readDeadline, $this->writeDeadline)) {
                throw new RuntimeException("WebSocket timed out while {$this->state}.");
            }
            if ($this->handshake !== null) {
                return $this->upgrade($this->handshake);
            }
            $this->flush();
            if ($this->peerClose !== null) {
                return $this->finishClose();
            }
            return $this->receive();
        } catch (Throwable $error) {
            // Never splice a protocol-error close into a partially written frame.
            try {
                if ($this->isOpen() && $this->offset === 0 && in_array($error->getCode(), [1002, 1007, 1009], true)) {
                    @fwrite($this->stream, Frames::encode(8, pack('n', $error->getCode())));
                }
            } finally {
                $this->abort();
            }
            throw $error;
        }
    }

    private function upgrade(Handshake $handshake): ?array
    {
        if ($this->state === 'connecting') {
            $read = null;
            $write = $except = [$this->stream];
            $ready = @stream_select($read, $write, $except, 0, 0);
            if ($ready === 0) {
                return null;
            }
            if ($ready === false || $except || @stream_socket_get_name($this->stream, true) === false) {
                throw new RuntimeException('WebSocket TCP connection failed.');
            }
            $this->state = 'handshake';
        }
        if ($this->state === 'handshake') {
            if (isset($handshake->context['ssl'])) {
                $tls = @stream_socket_enable_crypto(
                    $this->stream,
                    true,
                    STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
                );
                if ($tls === false) {
                    throw new RuntimeException('WebSocket TLS negotiation or certificate verification failed.');
                }
                if ($tls === 0) {
                    return null;
                }
            }
            $this->state = 'upgrading';
            $this->queue($handshake->request);
        }
        $this->flush();
        if ($this->output !== '') {
            return null;
        }
        $this->read();
        if (!$handshake->complete($this->input)) {
            return null;
        }
        $this->handshake = null;
        $this->state = 'open';
        $this->deadline = INF;
        return ['type' => 'open'];
    }

    private function receive(): ?array
    {
        $frame = $this->frames->take($this->input);
        if ($frame === null) {
            $this->read();
            $frame = $this->frames->take($this->input);
        }
        if ($this->frames->fragmented() || ($frame === null && $this->input !== '')) {
            $this->readDeadline = min($this->readDeadline, $this->expires());
        } else {
            $this->readDeadline = INF;
        }
        if ($frame === null || $frame['type'] === 'fragment') {
            return null;
        }
        if ($frame['type'] === 'close') {
            $this->peerClose = $frame['data'];
            $this->readDeadline = INF;
            if ($this->isOpen()) {
                $this->startClose($this->peerClose);
            }
            return $this->finishClose();
        }
        if (!$this->isOpen()) {
            return null;
        }
        if ($frame['type'] === 'ping') {
            $this->queue(Frames::encode(10, $frame['data']));
            return null;
        }
        return $frame;
    }

    private function finishClose(): ?array
    {
        if ($this->output !== '') {
            return null;
        }
        $payload = $this->peerClose;
        $this->abort();
        return [
            'type' => 'close',
            'code' => $payload === '' ? null : unpack('n', $payload)[1],
            'reason' => substr($payload, 2),
        ];
    }

    private function read(): void
    {
        $chunk = @fread($this->stream, self::CHUNK);
        if ($chunk === false || ($chunk === '' && feof($this->stream))) {
            throw new RuntimeException('WebSocket disconnected without a close handshake.');
        }
        $this->input .= $chunk;
    }

    private function queue(string $bytes): void
    {
        if ($this->output !== '') {
            // Only control frames can queue behind a write. Keep the latest
            // pending pong (RFC 6455 §5.5.3); close takes precedence.
            $this->control = $bytes;
            return;
        }
        $this->output = $bytes;
        $this->writeDeadline = $this->expires();
    }

    private function flush(): void
    {
        if ($this->output === '') {
            return;
        }
        $count = @fwrite($this->stream, substr($this->output, $this->offset, self::CHUNK));
        if ($count === false || ($count === 0 && feof($this->stream))) {
            throw new RuntimeException('WebSocket write failed.');
        }
        $this->offset += $count;
        if ($this->offset === strlen($this->output)) {
            $this->offset = 0;
            $this->output = $this->control;
            $this->control = '';
            $this->writeDeadline = $this->output === '' ? INF : $this->expires();
        }
    }

    private function expires(): float
    {
        return hrtime(true) / 1e9 + $this->timeout;
    }
}
