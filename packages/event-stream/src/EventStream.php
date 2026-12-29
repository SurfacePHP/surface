<?php

declare(strict_types=1);

namespace Surface\EventStream;

use Generator;
use InvalidArgumentException;
use LengthException;

final class EventStream
{
    private string $id = '';
    private ?int $retry = null;

    public function retryMs(): ?int
    {
        return $this->retry;
    }

    public function lastId(): string
    {
        return $this->id;
    }

    /** Consume one connection, preserving the last event ID across reconnects. */
    public function events(iterable $chunks, int $maxBytes = 1048576): Generator
    {
        if ($maxBytes < 1) {
            throw new InvalidArgumentException('Invalid event limit');
        }
        $line = $event = $data = '';
        $id = $this->id;
        $cr = false;
        $first = true;
        $size = 0;
        foreach ($chunks as $chunk) {
            for ($i = 0; $i < strlen($chunk); ++$i) {
                $c = $chunk[$i];
                $skip = $cr && $c === "\n";
                $cr = $c === "\r";
                if ($skip) {
                    continue;
                }
                if (!$cr && $c !== "\n") {
                    if (++$size > $maxBytes) {
                        throw new LengthException('Event exceeds byte limit');
                    }
                    $line .= $c;
                    continue;
                }
                if ($first && str_starts_with($line, "\xef\xbb\xbf")) {
                    $line = substr($line, 3);
                }
                $first = false;
                if (!preg_match('//u', $line)) {
                    throw new InvalidArgumentException('Invalid event encoding');
                }
                if ($line === '') {
                    $this->id = $id;
                    if ($data !== '') {
                        yield ['id' => $id, 'event' => $event === '' ? 'message' : $event, 'data' => substr($data, 0, -1)];
                    }
                    $event = $data = '';
                    $size = 0;
                    continue;
                }
                [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
                $line = '';
                if (str_starts_with($value, ' ')) {
                    $value = substr($value, 1);
                }
                if ($field === 'data') {
                    $data .= $value . "\n";
                } elseif ($field === 'event') {
                    $event = $value;
                } elseif ($field === 'id' && !str_contains($value, "\0")) {
                    $id = $value;
                } elseif ($field === 'retry' && preg_match('/^[0-9]{1,9}$/D', $value)) {
                    $this->retry = (int) $value;
                }
            }
        }
    }
}
