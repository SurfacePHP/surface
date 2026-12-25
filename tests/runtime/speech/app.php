<?php

declare(strict_types=1);

use Surface\App;
use Surface\Signal;
use Surface\Speech\Speech;
use Surface\Text;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

// Only run against the two inert command doubles installed by linux-speech.php.
$data = getenv('SURFACE_DATA_DIR');
if (!$data || getenv('PATH') !== "$data/bin" || !is_file("$data/probe")) {
    throw new LogicException('Use tests/linux-speech.php');
}

function requireSpeech(bool $ok, string $label): void
{
    if (!$ok) {
        throw new LogicException($label);
    }
    file_put_contents(getenv('SURFACE_DATA_DIR') . '/checks', "$label\n", FILE_APPEND);
}

function speechChecks(string $case): Generator
{
    [$available, $error] = yield Speech::available(...);
    if ($case === 'model' || $case === 'permissions') {
        requireSpeech($available === false && $error === null, 'Unavailable capability');
        [$session, $error] = yield Speech::recognize(...);
        requireSpeech($session === null && is_string($error) && $error !== '', 'Rejected configuration before capture');
        return 'Unavailable';
    }
    requireSpeech($available === true && $error === null, 'Local tools detected');
    [$session, $error] = yield static fn($then) => Speech::recognize($then, '123');
    requireSpeech($session === null && $error === 'invalid language', 'Rejected language');
    foreach ($case === 'sequence' ? ['abort', 'failure', 'retry'] : [$case] as $op) {
        file_put_contents(getenv('SURFACE_DATA_DIR') . '/mode', $op);
        [$session, $error] = yield static fn($then) => Speech::recognize($then, 'en-US');
        requireSpeech(is_string($session) && $session !== '' && $error === null, "Opened $op");
        $next = static fn($then) => Speech::next($session, $then);
        [$event, $error] = yield $next;
        requireSpeech($event === ['type' => 'start'] && $error === null, "Started $op");
        if ($op === 'close' || $op === 'kill') {
            return 'Recording fixture';
        }
        [$duplicate, $error] = yield Speech::recognize(...);
        requireSpeech($duplicate === null && $error === 'speech busy', "Refused concurrent $op");
        if ($op === 'abort') {
            $pending = static function ($then) use ($next): void {
                $next(static function ($value, $error) {
                    requireSpeech($value === null && $error === 'unknown speech session', 'Aborted pending request');
                });
                $next($then);
            };
            [$value, $error] = yield $pending;
            requireSpeech($value === null && $error === 'already waiting', 'Only one outstanding read');
            [$value, $error] = yield static fn($then) => Speech::abort($session, $then);
            requireSpeech($value === null && $error === null, 'Abort accepted');
        } else {
            [$value, $error] = yield static fn($then) => Speech::stop($session, $then);
            requireSpeech($value === null && $error === null, "Stop accepted $op");
            [$event, $error] = yield $next;
            if ($op === 'retry') {
                requireSpeech(
                    $event == ['type' => 'result', 'text' => 'Fixture Ω', 'isFinal' => true] && $error === null,
                    'Received final text',
                );
                [$event, $error] = yield $next;
            }
            $reason = $op === 'failure' ? 'speech process failed' : null;
            requireSpeech($event == ['type' => 'end', 'error' => $reason] && $error === null, "Terminal event $op");
        }
        [$event, $error] = yield $next;
        requireSpeech($event === null && $error === 'unknown speech session', "Stale session $op");
    }
    return 'Retry verified';
}

function advanceSpeech(Generator $sequence, Signal $status, ?array $reply = null): void
{
    try {
        $action = $reply === null ? $sequence->current() : $sequence->send($reply);
        if ($sequence->valid()) {
            $action(static fn($value, $error) => advanceSpeech($sequence, $status, [$value, $error]));
            return;
        }
        $status->value = $sequence->getReturn();
    } catch (Throwable $error) {
        $status->value = 'Failed: ' . $error->getMessage();
    }
    file_put_contents(getenv('SURFACE_DATA_DIR') . '/result', $status->value);
}

$status = new Signal('Testing', key: false);
App::run(static fn() => new Text('result', $status->value, fontSize: 20), 'Speech fixture', 540, 140);
advanceSpeech(speechChecks(getenv('SURFACE_SPEECH_TEST')), $status);
