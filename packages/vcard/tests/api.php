<?php

declare(strict_types=1);

use Surface\VCard\VCard;

if (!class_exists(VCard::class)) {
    require dirname(__DIR__) . '/src/VCard.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected vcard result');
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

$card = VCard::export('Alex, Jr.', ['+12025550123'], ['alex@example.org']);
$result = VCard::read($card);
$check($result['name'] === 'Alex, Jr.' && $result['phones'] === ['+12025550123']);
$note = "Hello\nEND:VCARD " . str_repeat('東', 80);
$long = VCard::export('Ω', note: $note);
$check(VCard::read($long)['note'] === $note && str_contains($long, "\r\n "));
$reject(fn() => VCard::read($card . $card));
$reject(fn() => VCard::export(''));
return true;
