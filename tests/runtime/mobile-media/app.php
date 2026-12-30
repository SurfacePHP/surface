<?php

declare(strict_types=1);

use Surface\App;
use Surface\AudioRecorder\AudioRecorder;
use Surface\Button;
use Surface\Column;
use Surface\ImageCropper\ImageCropper;
use Surface\NativePluginException;
use Surface\NativeRequest;
use Surface\Pdf\Pdf;
use Surface\Printing\Printing;
use Surface\Signal;
use Surface\Text;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

function mediaAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function expectRefusal(Closure $call, string $plugin, string $operation, string $reason): Generator
{
    try {
        yield $call();
    } catch (NativePluginException $error) {
        mediaAssert([$error->plugin, $error->operation, $error->reason] === [
            $plugin,
            $operation,
            $reason,
        ], $error->getMessage());
        return $reason;
    }
    throw new RuntimeException("Unexpected success: $plugin/$operation");
}

function cropProbes(): Generator
{
    $base = base64_decode(require __DIR__ . '/sample.php', true);
    mediaAssert(is_string($base) && str_starts_with($base, "\xff\xd8\xff"), 'Missing synthetic JPEG');
    $invalid = yield from expectRefusal(
        static fn() => ImageCropper::crop("\xff\xd8\xff", 0, 0, 1, 1),
        'image_cropper',
        'crop',
        'invalid',
    );
    $images = [];
    for ($i = 1; $i <= 8; ++$i) {
        $tag = "Exif\0\0II" . pack('vVvvvVvvV', 42, 8, 1, 0x112, 3, 1, $i, 0, 0);
        $source = "\xff\xd8\xff\xe1" . pack('n', strlen($tag) + 2) . $tag . substr($base, 2);
        [$width, $height] = $i <= 4 ? [48, 32] : [32, 48];
        $bounds = yield from expectRefusal(
            static fn() => ImageCropper::crop($source, $width - 1, 0, 2, 1),
            'image_cropper',
            'crop',
            'bounds',
        );
        $png = yield ImageCropper::crop($source, 3, 5, $width - 6, $height - 10);
        $images[] = ['orientation' => $i, 'input' => hash('sha256', $source), 'bounds' => $bounds, 'png' => $png];
    }
    return ['name' => 'Crops', 'base' => hash('sha256', $base), 'invalid' => $invalid, 'images' => $images];
}

function mediaAction(string $name): Generator
{
    $result = [];
    switch ($name) {
        case 'Deny':
            $result['start'] = yield from expectRefusal(AudioRecorder::start(...), 'audio_recorder', 'start', 'denied');
            $result['permission'] = yield AudioRecorder::requestPermission();
            break;
        case 'Allow':
            $result['permission'] = yield AudioRecorder::requestPermission();
            break;
        case 'Record':
            $result['started'] = yield AudioRecorder::start();
            $result['duplicate'] = yield from expectRefusal(
                AudioRecorder::start(...),
                'audio_recorder',
                'start',
                'busy',
            );
            break;
        case 'Pause':
            $result['paused'] = yield AudioRecorder::pause();
            $result['duplicate'] = yield from expectRefusal(
                AudioRecorder::pause(...),
                'audio_recorder',
                'pause',
                'invalid-state',
            );
            break;
        case 'Resume':
            $result['resumed'] = yield AudioRecorder::resume();
            $result['duplicate'] = yield from expectRefusal(
                AudioRecorder::resume(...),
                'audio_recorder',
                'resume',
                'invalid-state',
            );
            break;
        case 'Stop':
            $path = yield AudioRecorder::stop();
            mediaAssert(
                realpath(dirname($path)) === realpath(getenv('SURFACE_DATA_DIR'))
                && !is_link($path)
                && is_file($path)
                && filesize($path) > 0,
                'Invalid output location',
            );
            $result = ['file' => basename($path), 'bytes' => filesize($path), 'sha256' => hash_file('sha256', $path)];
            $result['duplicate'] = yield from expectRefusal(
                AudioRecorder::stop(...),
                'audio_recorder',
                'stop',
                'invalid-state',
            );
            break;
        case 'Discard':
            $result['active'] = yield AudioRecorder::cancel();
            $result['again'] = yield AudioRecorder::cancel();
            break;
        case 'Inspect':
            $result['cancel'] = yield AudioRecorder::cancel();
            break;
        case 'Print':
            static $printed = 0;
            $result['available'] = yield Printing::available();
            $pdf = Pdf::text($printed++ === 0 ? 'Surface test preview' : 'Surface another preview');
            $result['document'] = hash('sha256', $pdf);
            $result['outcome'] = yield Printing::pdf($pdf, 'Surface Test');
            break;
        default:
            throw new LogicException('Unknown media action');
    }
    $state = yield AudioRecorder::status();
    clearstatcache();
    $files = array_values(array_filter(scandir(getenv('SURFACE_DATA_DIR')), static fn($file) => str_ends_with(
        $file,
        '.m4a',
    )));
    sort($files, SORT_STRING);
    return compact('name', 'result', 'state', 'files');
}

function mediaContinue(Generator $steps, Closure $finish, mixed $value = null, ?Throwable $error = null): void
{
    try {
        $request = $error ? $steps->throw($error) : (func_num_args() === 2 ? $steps->current() : $steps->send($value));
        if (!$steps->valid()) {
            $finish($steps->getReturn());
            return;
        }
        mediaAssert($request instanceof NativeRequest, 'Expected a native operation');
        $request->then(
            static fn($response) => mediaContinue($steps, $finish, $response),
            static fn(Throwable $e) => mediaContinue($steps, $finish, null, $e),
        );
    } catch (Throwable $failure) {
        $finish(['name' => 'Error', 'error' => $failure->getMessage()]);
    }
}

$dir = getenv('SURFACE_DATA_DIR');
mediaAssert($dir && is_dir($dir), 'Missing application data directory');
$busy = new Signal(true, key: false);
$status = new Signal('Cropping', key: false);
$rows = [];
$finish = static function (array $row) use (&$rows, $dir, $busy, $status): void {
    $rows[] = $row;
    $bytes = json_encode($rows, JSON_THROW_ON_ERROR);
    mediaAssert(
        file_put_contents("$dir/media.tmp", $bytes) === strlen($bytes) && rename("$dir/media.tmp", "$dir/media.json"),
        'Cannot save results',
    );
    $status->value = $row['name'] . ' ' . ($row['state']['state'] ?? 'finished');
    $busy->value = false;
};
$press = static function (string $name) use ($busy, $status, $finish): void {
    if ($busy->value) {
        return;
    }
    $status->value = 'Pending ' . $name;
    $busy->value = true;
    mediaContinue(mediaAction($name), $finish);
};
$actions = ['Deny', 'Allow', 'Record', 'Pause', 'Resume', 'Stop', 'Discard', 'Inspect', 'Print'];
App::run(
    static fn() => new Column(
        'media',
        [
            new Text('indicator', $status->value, fontSize: 18),
            ...array_map(
                static fn($name) => new Button(
                    strtolower($name),
                    $name,
                    static fn() => $press($name),
                    disabled: $busy->value,
                ),
                $actions,
            ),
        ],
        spacing: 6,
        padding: 16,
    ),
    'Media checks',
);
mediaContinue(cropProbes(), $finish);
