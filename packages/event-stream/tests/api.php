<?php

declare(strict_types=1);

use Surface\EventStream\EventStream;

if (!class_exists(EventStream::class)) {
    require dirname(__DIR__) . '/src/EventStream.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected event-stream result');
    }
};
$reject = static function (callable $call, string $expected = InvalidArgumentException::class): void {
    try {
        $call();
    } catch (Throwable $error) {
        if ($error instanceof $expected) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Expected $expected");
};

$stream = new EventStream();
$chunks = ["id: 7\r\ndata: one\r", "\ndata: two\r\n\r\n"];
$result = iterator_to_array($stream->events($chunks));
$check($result === [['id' => '7', 'event' => 'message', 'data' => "one\ntwo"]]);
$data = "\xef\xbb\xbfretry: 300\n:comment\nevent: item\ndata: Ω\n\ndata: unfinished";
$next = iterator_to_array($stream->events(str_split($data)));
$check($next === [['id' => '7', 'event' => 'item', 'data' => 'Ω']]);
$check($stream->retryMs() === 300 && $stream->lastId() === '7');
$reject(fn() => iterator_to_array($stream->events(["\xff\n"])));
$reject(fn() => iterator_to_array($stream->events(['large'], 2)), LengthException::class);
return true;
