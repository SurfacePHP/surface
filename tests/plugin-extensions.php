<?php

declare(strict_types=1);

use Surface\Files\Files;
use Surface\Haptics\Haptics;
use Surface\NativePluginException;
use Surface\NativeRequest;
use Surface\Screenshots\Screenshots;
use Surface\Share\Share;

require dirname(__DIR__) . '/autoload.php';
foreach (['Files', 'Haptics', 'Share', 'Screenshots'] as $class) {
    require dirname(__DIR__) . '/plugins/' . strtolower($class) . "/src/{$class}.php";
}

final class ExtensionFixture
{
    public static array $expected;
    public static mixed $outcome;
    public static int $calls = 0;
}

function surface_native_call(string $plugin, string $operation, string $payload): string
{
    $expected = ExtensionFixture::$expected;
    $outcome = ExtensionFixture::$outcome;
    $actual = [$plugin, $operation, json_decode($payload, true, flags: JSON_THROW_ON_ERROR)];
    ExtensionFixture::$calls++;
    if ($actual === [$expected[0], 'poll', ['request' => '42']]) {
        return json_encode(
            $outcome === 'error'
                ? ['ok' => false, 'error' => 'Unavailable']
                : ['ok' => true, 'value' => ['done' => true, 'value' => $outcome]],
            JSON_THROW_ON_ERROR,
        );
    }
    if ($actual !== $expected) {
        throw new LogicException('Unexpected dispatch: ' . json_encode($actual));
    }
    return '{"ok":true,"value":{"request":"42"}}';
}

$file = ['base64' => 'YWJj', 'size' => 3, 'mimeType' => 'text/plain'];
$tests = [
    [
        'files',
        'pickMany',
        ['mimeType' => 'text/plain', 'limit' => 3],
        fn() => Files::pickMany('text/plain', 3),
        [$file, $file],
    ],
    ['files', 'pickMany', ['mimeType' => '*/*', 'limit' => 8], fn() => Files::pickMany(), null],
    ['files', 'open', ['mimeType' => '*/*'], fn() => Files::open(), null],
    [
        'files',
        'open',
        ['mimeType' => 'text/plain'],
        fn() => Files::open('text/plain'),
        ['id' => 'a', 'mimeType' => 'text/plain', 'size' => 3, 'name' => 'Ω'],
    ],
    ['files', 'read', ['id' => 'a'], fn() => Files::read('a'), ['base64' => 'YWJj', 'eof' => false]],
    ['files', 'read', ['id' => 'a'], fn() => Files::read('a'), ['base64' => '', 'eof' => true]],
    ['files', 'close', ['id' => 'a'], fn() => Files::close('a'), true],
    ['haptics', 'pattern', ['timings' => [15, 20, 80]], fn() => Haptics::pattern([15, 20, 80]), true],
    ['haptics', 'pattern', ['timings' => [80], 'amplitude' => 123], fn() => Haptics::pattern([80], 123), false],
    ['share', 'chooseText', ['text' => 'Surface'], fn() => Share::chooseText('Surface'), 'test.app'],
    ['share', 'chooseFiles', ['paths' => ['/a', '/b']], fn() => Share::chooseFiles(['/a', '/b']), null],
    ['screenshots', 'watchRecording', [], fn() => Screenshots::watchRecording(), false],
    ['screenshots', 'nextRecordingChange', [], fn() => Screenshots::nextRecordingChange(), true],
    ['screenshots', 'nextRecordingChange', [], fn() => Screenshots::nextRecordingChange(), null],
    ['screenshots', 'stopWatching', [], fn() => Screenshots::stopWatching(), true],
];
$routes = new ReflectionClass(Surface\PreviewPlugins::class)->getConstant('PLUGINS');
foreach ($tests as [$id, $op, $args, $invoke, $value]) {
    ExtensionFixture::$expected = [$id, $op, $args];
    if (!in_array($op, $routes[$id], true)) {
        throw new LogicException("Missing preview route: $id.$op");
    }
    foreach ([$value, 'error', $value] as $outcome) {
        ExtensionFixture::$outcome = $outcome;
        ExtensionFixture::$calls = 0;
        $pending = $invoke();
        if (
            !$pending instanceof NativeRequest
            || !$pending->poll()
            || !$pending->poll()
            || ExtensionFixture::$calls !== 2
        ) {
            throw new LogicException("Invalid request for $id.$op");
        }
        try {
            if ($pending->result() !== $outcome || $outcome === 'error') {
                throw new LogicException("Wrong result for $id.$op");
            }
        } catch (NativePluginException $e) {
            if ($outcome !== 'error' || $e->reason !== 'Unavailable' || $e->operation !== $op) {
                throw $e;
            }
        }
    }
    echo "$id.$op: request, result, failure, retry passed\n";
}
$invalid = [
    fn() => Files::pickMany('', 1),
    fn() => Files::pickMany('image/*', 0),
    fn() => Files::pickMany('image/*', 17),
    fn() => Files::pickMany('image/png/extra'),
    fn() => Haptics::pattern([]),
    fn() => Haptics::pattern([20, 10]),
    fn() => Haptics::pattern([20, 0, 20]),
    fn() => Haptics::pattern([1 => 5]),
    fn() => Haptics::pattern([true]),
    fn() => Haptics::pattern([1001]),
    fn() => Haptics::pattern(array_fill(0, 7, 800)),
    fn() => Haptics::pattern(array_fill(0, 33, 1)),
    fn() => Haptics::pattern([12], 256),
    fn() => Share::chooseText(''),
    fn() => Share::chooseFiles([]),
    fn() => Share::chooseFiles(['relative']),
    fn() => Share::chooseFiles(["/invalid\0"]),
];
foreach ($invalid as $probe) {
    ExtensionFixture::$calls = 0;
    try {
        $probe();
        throw new LogicException('Invalid input accepted');
    } catch (InvalidArgumentException) {
        if (ExtensionFixture::$calls) {
            throw new LogicException('Invalid input dispatched');
        }
    }
}
echo count($invalid) . " invalid inputs rejected before dispatch\n";
