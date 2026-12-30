<?php

declare(strict_types=1);

use Surface\App;
use Surface\BackgroundTasks\BackgroundTasks;
use Surface\Biometrics\Biometrics;
use Surface\Camera\Camera;
use Surface\Clipboard\Clipboard;
use Surface\Column;
use Surface\Device\Device;
use Surface\Editor\Editor;
use Surface\ForceUpdate\ForceUpdate;
use Surface\NativeRequest;
use Surface\Network\Network;
use Surface\Nsh;
use Surface\Permissions\Permissions;
use Surface\Photos\Photos;
use Surface\Push\Push;
use Surface\RichEditor\RichEditor;
use Surface\Shortcuts\Shortcuts;
use Surface\Speech\Speech;
use Surface\Terminal\Terminal;
use Surface\TextToSpeech\TextToSpeech;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

// Run only in a throwaway hosted desktop session, with an empty data directory.
// Never read the system clipboard until this process has successfully written it.
$dir = getenv('SURFACE_TEST_OUTPUT');
$pass = getenv('SURFACE_TEST_PASS');
if (
    getenv('RUNNER_ENVIRONMENT') !== 'github-hosted'
    || getenv('GITHUB_REPOSITORY') !== 'SurfacePHP/surface'
    || !is_dir($dir)
    || !in_array($pass, ['1', '2'], true)
    || file_exists("$dir/events.jsonl")
) {
    throw new RuntimeException('Missing isolated profile');
}
function observed(string $step, bool $ok, mixed $value = true): void
{
    static $seen = [];
    $ok = $ok && !isset($seen[$step]);
    $seen[$step] = true;
    $line = json_encode([$step, $ok, $value], JSON_THROW_ON_ERROR) . "\n";
    if (
        file_put_contents(getenv('SURFACE_TEST_OUTPUT') . '/events.jsonl', $line, FILE_APPEND) !== strlen($line)
        || !$ok
    ) {
        throw new LogicException("Failed check: $step");
    }
}

function operations(int $pass): Generator
{
    $system = PHP_OS_FAMILY === 'Windows' ? 'windows' : 'macos';
    $device = Device::info();
    observed(
        'device',
        $device['platform'] === $system
        && $device['architecture'] === ($system === 'windows' ? 'x86_64' : 'aarch64')
        && $device['family'] === ($system === 'windows' ? 'windows' : 'unix'),
        $system,
    );
    foreach ([
        'invalid-build' => static fn() => ForceUpdate::check(0),
        'invalid-task' => static fn() => BackgroundTasks::schedule(0, 0),
        'invalid-delay' => static fn() => BackgroundTasks::schedule(123, -1),
        'invalid-cancel' => static fn() => BackgroundTasks::cancel(-1),
        'invalid-pin' => static fn() => Shortcuts::pin('', 'Test'),
    ] as $step => $call) {
        try {
            $call();
            throw new LogicException("Accepted $step");
        } catch (InvalidArgumentException) {
            observed($step, true);
        }
    }
    $expected = $pass === 1 ? [] : [391];
    $due = yield 'restored' => BackgroundTasks::drain();
    observed('restored', $due === $expected, $due);
    observed('schedule', (yield 'schedule' => BackgroundTasks::schedule(389, 3600)) === true);
    observed('replace', (yield 'replace' => BackgroundTasks::schedule(389, 0)) === true);
    observed('cancel', (yield 'cancel' => BackgroundTasks::cancel(389)) === true);
    observed('cancel-again', (yield 'cancel-again' => BackgroundTasks::cancel(389)) === true);
    observed('empty', (yield 'empty' => BackgroundTasks::drain()) === []);
    observed('enqueue', (yield 'enqueue' => BackgroundTasks::schedule(390, 0)) === true);
    $due = yield 'due' => BackgroundTasks::drain();
    observed('due', $due === [390], $due);
    observed('consumed', (yield 'consumed' => BackgroundTasks::drain()) === []);
    if ($pass === 1) {
        observed('persist', (yield 'persist' => BackgroundTasks::schedule(391, 0)) === true);
    }
    foreach ([42, 43, 1] as $minimum) {
        $update = yield "update-$minimum" => ForceUpdate::check($minimum);
        observed(
            "update-$minimum",
            $update['installed'] === 42 && $update['minimum'] === $minimum && $update['required'] === $minimum > 42,
            $update['required'],
        );
    }
    $marker = "Test-$pass-Ω-" . bin2hex(random_bytes(8));
    observed('write', (yield 'write' => Clipboard::writeText($marker)) === true);
    observed('read', (yield 'read' => Clipboard::readText()) === $marker, hash('sha256', $marker));
    observed('idle', (yield 'idle' => TextToSpeech::isSpeaking()) === false);
    observed('stop', (yield 'stop' => TextToSpeech::stop()) === true);
    observed('still-idle', (yield 'still-idle' => TextToSpeech::isSpeaking()) === false);
    observed('ids', (yield 'ids' => Shortcuts::ids()) === []);
    observed('take', (yield 'take' => Shortcuts::take()) === null);
    observed('take-again', (yield 'take-again' => Shortcuts::take()) === null);
    observed('pin-unavailable', (yield 'pin-unavailable' => Shortcuts::pin('fixture', 'Test')) === false);
    observed('no-shortcut', (yield 'no-shortcut' => Shortcuts::ids()) === []);
    foreach ([1, 2] as $n) {
        $status = yield "network-$n" => Network::status();
        observed(
            "network-$n",
            is_bool($status['connected'])
            && is_array($status['transports'])
            && (
                $system === 'windows'
                    ? is_bool($status['internet']) && is_bool($status['validated'])
                    : is_bool($status['expensive'])
                    && $status['internet'] === null
                    && $status['validated'] === null
            ),
        );
        $access = yield "access-$n" => Permissions::status('camera');
        observed(
            "access-$n",
            $access['permission'] === 'camera'
            && is_bool($access['granted'])
            && $access['shouldShowRationale'] === false,
            $access['granted'],
        );
        $camera = yield "camera-$n" => Camera::isAvailable();
        observed("camera-$n", is_bool($camera), $camera);
        $bio = yield "bio-$n" => Biometrics::isAvailable();
        observed("bio-$n", is_bool($bio), $bio);
    }
}

function advance(Generator $steps, mixed $answer = null): void
{
    $request = func_num_args() === 1 ? $steps->current() : $steps->send($answer);
    if (!$steps->valid()) {
        finished('native');
        return;
    }
    $step = $steps->key();
    if (!$request instanceof NativeRequest) {
        throw new LogicException("Invalid request: $step");
    }
    $request->then(static fn($value) => advance($steps, $value), static function (Throwable $error) use ($step) {
        observed($step, false, $error::class);
    });
}

function finished(string $group): void
{
    static $done = [];
    observed("done-$group", !isset($done[$group]));
    $done[$group] = true;
    if (count($done) === 9) {
        Nsh::call('Application.quit');
    }
}

function result(string $step, Closure $accept, ?Closure $next = null): Closure
{
    return static function ($value = null, $error = null) use ($step, $accept, $next) {
        observed($step, $error === null && $accept($value));
        if ($next) {
            $next();
        } else {
            finished($step);
        }
    };
}

function rewriteTerminal(): void
{
    $text = 'After ' . getenv('SURFACE_TEST_PASS');
    Terminal::write('term', $text, static fn() => Terminal::text('term', result(
        'terminal',
        static fn($v) => rtrim($v) === $text,
    )));
}

function resetTerminal(): void
{
    Terminal::reset('term', static fn() => Terminal::text('term', result(
        'reset',
        static fn($v) => trim($v) === '',
        rewriteTerminal(...),
    )));
}

App::run(
    new Column('controls', [
        Editor::view('code', 'Original', 'php', class: 'w-96 h-24'),
        RichEditor::view('doc', class: 'w-96 h-24'),
        Terminal::view('term', class: 'w-96 h-24'),
    ]),
    'Desktop operations',
    500,
    460,
);
Editor::setValue('code', "Changed $pass", static fn() => Editor::value('code', result(
    'editor',
    static fn($v) => $v === "Changed $pass",
)));
RichEditor::insertText('doc', "Inserted $pass", static fn() => RichEditor::document('doc', result(
    'rich',
    static fn($v) => (
        json_decode(
            json_encode($v, JSON_THROW_ON_ERROR),
            true,
            flags: JSON_THROW_ON_ERROR,
        )['content'][0]['content'][0]['text'] === "Inserted $pass"
    ),
)));
Terminal::write('term', 'Before', static fn() => Terminal::text('term', result(
    'written',
    static fn($v) => rtrim($v) === 'Before',
    resetTerminal(...),
)));
Speech::available(result('speech', is_bool(...)));
Photos::access(result('photos', static fn($v) => in_array(
    $v,
    ['unavailable', 'denied', 'authorized', 'limited', 'notDetermined'],
    true,
)));
Photos::pickerAvailable(result('picker', is_bool(...)));
Push::available(result('push', is_bool(...)));
Push::setPresentation(true, false, true, false, 'probe', static fn() => Push::presentation(
    result(
        'thread',
        static fn($v) => (array) $v == ['banner' => true, 'list' => false, 'sound' => true, 'badge' => false],
    ),
    'probe',
));
advance(operations((int) $pass));
