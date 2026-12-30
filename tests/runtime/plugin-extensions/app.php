<?php

declare(strict_types=1);

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

use Surface\App;
use Surface\Button;
use Surface\Column;
use Surface\Files\Files;
use Surface\Haptics\Haptics;
use Surface\NativePluginException;
use Surface\NativeRequest;
use Surface\Screenshots\Screenshots;
use Surface\Share\Share;
use Surface\Signal;
use Surface\Storage;
use Surface\SystemWindow;
use Surface\Text;

// The Linux test runs on a private display with synthetic documents. Retain
// only the count and content digests so a partial selection is diagnosable.
function extensionObservation(string $event, mixed $value): void
{
    $dir = getenv('SURFACE_DATA_DIR');
    if ($dir && is_file("$dir/document-fixture")) {
        $record = json_encode(compact('event', 'value'), JSON_THROW_ON_ERROR);
        file_put_contents("$dir/documents.jsonl", "$record\n", FILE_APPEND | LOCK_EX);
    }
}

function verifyDocument(array $file): string
{
    $body = base64_decode($file['base64'], true);
    if ($file['mimeType'] !== 'text/plain' || $body === false || strlen($body) !== $file['size']) {
        throw new RuntimeException('Wrong MIME type, size or encoding');
    }
    return $body;
}

function extensionAction(string $op): Generator
{
    $samples = ["Surface Alpha\n", "Surface Bravo\n"];
    switch ($op) {
        case 'single':
            $picked = yield Files::pick('text/plain');
            if ($picked === null) {
                return 'Cancelled';
            }
            return verifyDocument($picked) === $samples[0] ? 'Alpha verified' : 'Wrong sample';
        case 'multiple':
        case 'limit':
            $picked = yield Files::pickMany('text/plain', $op === 'limit' ? 1 : 4);
            if ($picked === null) {
                return 'Cancelled';
            }
            $bytes = array_map(verifyDocument(...), $picked);
            sort($bytes);
            extensionObservation('documents', array_map(static fn($text) => hash('sha256', $text), $bytes));
            return $bytes === $samples ? 'Both documents verified' : 'Unexpected selection';
        case 'stream':
            $doc = yield Files::open('text/plain');
            if ($doc === null) {
                return 'Cancelled';
            }
            $id = $doc['id'];
            $body = '';
            $chunks = 0;
            try {
                if (!is_string($id) || $id === '' || $doc['mimeType'] !== 'text/plain' || !$doc['name']) {
                    throw new RuntimeException('Malformed document handle');
                }
                try {
                    yield Files::close($id . '-invalid');
                    return 'Wrong handle closed';
                } catch (NativePluginException $e) {
                    if (!str_contains($e->reason, 'closed')) {
                        throw $e;
                    }
                }
                do {
                    $chunk = yield Files::read($id);
                    $decoded = base64_decode($chunk['base64'], true);
                    if (
                        $decoded === false
                        || strlen($decoded) > 65536
                        || ++$chunks > 128
                        || $chunk['eof'] !== ($decoded === '')
                    ) {
                        throw new RuntimeException('Malformed document chunk');
                    }
                    $body .= $decoded;
                } while (!$chunk['eof']);
            } finally {
                $closed = yield Files::close($id);
            }
            if ($closed !== true) {
                throw new RuntimeException('Document did not close');
            }
            try {
                yield Files::read($id);
                return 'Closed handle accepted';
            } catch (NativePluginException $e) {
                if (!str_contains($e->reason, 'closed')) {
                    throw $e;
                }
            }
            if ($chunks < 3 || $doc['size'] !== strlen($body)) {
                return 'Invalid stream';
            }
            return match ($body) {
                str_repeat("Surface sample\n", 8000) => 'Stream and close verified',
                str_repeat("Surface sample\n", 80000) => 'Large stream verified',
                default => 'Invalid stream',
            };
        case 'text':
            $target = yield Share::chooseText('Surface chooser test');
            return $target === null ? 'Chooser dismissed' : "Text target $target";
        case 'share':
            $storage = new Storage('dev.surfacephp.extensions');
            $paths = [];
            foreach ($samples as $i => $body) {
                $storage->write("sample-$i.txt", $body);
                $paths[] = $storage->directory() . "/sample-$i.txt";
            }
            $target = yield Share::chooseFiles($paths);
            return $target === null ? 'Chooser dismissed' : "File target $target";
        case 'pattern':
            $feedback = yield Haptics::feedback();
            $wave = yield Haptics::pattern([47, 123, 71]);
            $strength = yield Haptics::pattern([25], 175);
            if (!is_bool($feedback) || !is_bool($strength) || !is_bool($wave)) {
                throw new RuntimeException('Invalid haptic response');
            }
            return ($wave ? 'Pattern requested' : 'No vibrator') . ($strength ? ' with intensity' : ' default only');
        case 'observe':
            $initial = yield Screenshots::watchRecording();
            if (!is_bool($initial) || $initial !== yield Screenshots::watchRecording()) {
                throw new RuntimeException('Inconsistent observer');
            }
            return $initial ? 'Watching active' : 'Watching idle';
        case 'next':
            return match (yield Screenshots::nextRecordingChange()) {
                true => 'Recording started',
                false => 'Recording ended',
                null => 'Empty queue',
            };
        case 'stop':
            if ((yield Screenshots::stopWatching()) !== true || (yield Screenshots::stopWatching()) !== true) {
                return 'Stop failed';
            }
            try {
                yield Screenshots::nextRecordingChange();
            } catch (NativePluginException $e) {
                if (str_contains($e->reason, 'watchRecording')) {
                    return 'Observer released';
                }
                throw $e;
            }
            return 'Stale observer';
        case 'guard':
            $shield = static fn(bool $value) => static fn(Closure $done) => SystemWindow::privacyShield($value, $done);
            yield $shield(true);
            $active = yield Screenshots::isProtected();
            yield Screenshots::protect(false);
            $stillActive = yield Screenshots::isProtected();
            yield Screenshots::protect(true);
            yield $shield(false);
            $stillProtected = yield Screenshots::isProtected();
            $denied = false;
            try {
                $image = yield Screenshots::capture();
                unlink($image);
            } catch (NativePluginException $e) {
                $denied = str_contains($e->reason, 'protected');
            }
            yield Screenshots::protect(false);
            $cleared = !yield Screenshots::isProtected();
            if (!$active || !$stillActive || !$stillProtected || !$denied || !$cleared) {
                return 'Protection conflict ' . implode('', array_map(intval(...), [
                    $active,
                    $stillActive,
                    $stillProtected,
                    $denied,
                    $cleared,
                ]));
            }
            $image = yield Screenshots::capture();
            try {
                $info = getimagesize($image);
                return $info && min($info[0], $info[1]) > 200 && $info[2] === IMAGETYPE_PNG
                    ? 'Shield and PNG verified'
                    : 'Invalid PNG';
            } finally {
                unlink($image);
            }
    }
    throw new LogicException('Unknown test');
}

function advance(Generator $steps, Signal $status, Signal $busy, mixed $value = null, ?Throwable $error = null): void
{
    try {
        $operation = $error
            ? $steps->throw($error)
            : (func_num_args() === 3 ? $steps->current() : $steps->send($value));
        if (!$steps->valid()) {
            $status->value = $steps->getReturn();
            extensionObservation('result', $status->value);
            $busy->value = false;
            return;
        }
        $resume = static fn($v) => advance($steps, $status, $busy, $v);
        $reject = static fn(Throwable $e) => advance($steps, $status, $busy, null, $e);
        if ($operation instanceof NativeRequest) {
            $operation->then($resume, $reject);
        } else {
            $operation(static fn($v, $error) => $error === null ? $resume($v) : $reject(new RuntimeException($error)));
        }
    } catch (Throwable $e) {
        $busy->value = false;
        $status->value = $e instanceof NativePluginException ? $e->reason : $e->getMessage();
        extensionObservation('error', $status->value);
    }
}

$buttons = [
    'single' => 'Single',
    'multiple' => 'Multiple',
    'limit' => 'Limit',
    'stream' => 'Stream',
    'text' => 'Message',
    'share' => 'Attachments',
    'pattern' => 'Pattern',
    'observe' => 'Observe',
    'next' => 'Transition',
    'stop' => 'Release',
    'guard' => 'Shield',
];
$status = new Signal('Ready', key: false);
$busy = new Signal(false, key: false);
$start = static function (string $name) use ($status, $busy): void {
    if (!$busy->value) {
        $busy->value = true;
        extensionObservation('action', $name);
        $status->value = 'Pending';
        advance(extensionAction($name), $status, $busy);
    }
};
App::run(
    static fn() => new Column(
        'probe',
        [
            new Text('status', $status->value, fontSize: 18),
            ...array_map(
                static fn($id, $label) => new Button($id, $label, static fn() => $start($id), disabled: $busy->value),
                array_keys($buttons),
                array_values($buttons),
            ),
        ],
        spacing: 8,
        padding: 16,
    ),
    'Extension checks',
    480,
    690,
);
