<?php

declare(strict_types=1);

use Surface\Subtitles\Subtitles;

if (!class_exists(Subtitles::class)) {
    require dirname(__DIR__) . '/src/Subtitles.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected subtitles result');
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

$cues = [[1250, 2500, 'Hello & welcome']];
$result = Subtitles::export($cues);
$check($result === "WEBVTT\n\n1\n00:00:01.250 --> 00:00:02.500\nHello &amp; welcome\n\n");
$check(str_contains(Subtitles::export($cues, 'srt'), "00:00:02,500\r\n"));
$reject(fn() => Subtitles::export([[1, 1, 'x']]));
$reject(fn() => Subtitles::export([[0, 1, "x\n\ny"]]));
return true;
