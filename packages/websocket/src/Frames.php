<?php

declare(strict_types=1);

namespace Surface\WebSocket;

use RuntimeException;

/** @internal RFC 6455 client framing. Protocol errors carry the wire close code. */
final class Frames
{
    private int $opcode = 0;
    private int $fragments = 0;
    private string $message = '';

    public function __construct(private readonly int $limit) {}

    public static function encode(int $opcode, string $data): string
    {
        $length = strlen($data);
        $header = chr(0x80 | $opcode) . match (true) {
            $length < 126 => chr(0x80 | $length),
            $length <= 65535 => "\xfe" . pack('n', $length),
            default => "\xff" . pack('NN', 0, $length),
        };
        $key = random_bytes(4);
        return $header . $key . ($data ^ str_repeat($key, intdiv($length + 3, 4)));
    }

    public static function validCode(int $code): bool
    {
        return ($code >= 1000 && $code <= 1003) || ($code >= 1007 && $code <= 1014)
            || ($code >= 3000 && $code <= 4999);
    }

    public function fragmented(): bool
    {
        return $this->opcode !== 0;
    }

    /** Consume at most one frame, keeping partial frames in the caller's buffer.
     * @return array{type: string, data: string}|null
     */
    public function take(string &$input): ?array
    {
        if (strlen($input) < 2) {
            return null;
        }
        $first = ord($input[0]);
        $final = ($first & 0x80) !== 0;
        $opcode = $first & 0x0f;
        $length = ord($input[1]);
        if (($first & 0x70) !== 0 || $length >= 128 || !in_array($opcode, [0, 1, 2, 8, 9, 10], true)
            || ($opcode >= 8 && (!$final || $length > 125))
            || ($opcode < 8 && ($opcode === 0) !== $this->fragmented())) {
            throw new RuntimeException('Invalid WebSocket frame header or continuation.', 1002);
        }
        $offset = 2;
        if ($length === 126) {
            if (strlen($input) < 4) {
                return null;
            }
            $length = unpack('n', $input, 2)[1];
            $offset = 4;
            if ($length < 126) {
                throw new RuntimeException('Non-minimal WebSocket frame length.', 1002);
            }
        } elseif ($length === 127) {
            if (strlen($input) < 10) {
                return null;
            }
            if (ord($input[2]) >= 128) {
                throw new RuntimeException('Invalid WebSocket frame length.', 1002);
            }
            // Reject oversized lengths before converting to a platform integer.
            if (strcmp(substr($input, 2, 8), pack('NN', 0, $this->limit)) > 0) {
                throw new RuntimeException('WebSocket frame too large.', 1009);
            }
            $length = unpack('N', $input, 6)[1];
            $offset = 10;
            if ($length <= 65535) {
                throw new RuntimeException('Non-minimal WebSocket frame length.', 1002);
            }
        }
        if ($opcode < 8 && ($length > $this->limit - strlen($this->message) || $this->fragments >= 1024)) {
            throw new RuntimeException('WebSocket message exceeds size or fragment limit.', 1009);
        }
        if (strlen($input) < $offset + $length) {
            return null;
        }
        $data = substr($input, $offset, $length);
        $input = substr($input, $offset + $length);
        if ($opcode >= 8) {
            if ($opcode === 8 && $data !== '') {
                if ($length < 2 || !self::validCode(unpack('n', $data)[1])) {
                    throw new RuntimeException('Invalid WebSocket close code.', 1002);
                }
                if (!preg_match('//u', substr($data, 2))) {
                    throw new RuntimeException('Invalid UTF-8 close reason.', 1007);
                }
            }
            return ['type' => match ($opcode) { 8 => 'close', 9 => 'ping', 10 => 'pong' }, 'data' => $data];
        }
        if ($opcode !== 0) {
            $this->opcode = $opcode;
        }
        $this->message .= $data;
        ++$this->fragments;
        if (!$final) {
            return ['type' => 'fragment', 'data' => ''];
        }
        if ($this->opcode === 1 && !preg_match('//u', $this->message)) {
            throw new RuntimeException('Invalid UTF-8 text message.', 1007);
        }
        $event = ['type' => $this->opcode === 1 ? 'text' : 'binary', 'data' => $this->message];
        $this->message = '';
        $this->opcode = $this->fragments = 0;
        return $event;
    }
}
