<?php

declare(strict_types=1);

use Surface\BackgroundTasks\BackgroundTasks;
use Surface\Ble\Ble;
use Surface\Calendar\Calendar;
use Surface\Camera\Camera;
use Surface\Clipboard\Clipboard;
use Surface\Contacts\Contacts;
use Surface\Device\Device;
use Surface\ForceUpdate\ForceUpdate;
use Surface\Location\Location;
use Surface\NativeMaps\NativeMaps;
use Surface\Network\Network;
use Surface\Notifications\Notifications;
use Surface\QrScanner\QrScanner;
use Surface\Share\Share;
use Surface\Shortcuts\Shortcuts;
use Surface\TextToSpeech\TextToSpeech;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

function invalidInput(Closure $action): void
{
    try {
        $action();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new LogicException('Accepted invalid input');
}

function mode(string $mode): void
{
    file_put_contents(getenv('HOME') . '/mode', $mode);
}

function actions(string $name): Generator
{
    $home = getenv('HOME');
    switch ($name) {
        case 'device':
            $expected = ['platform' => 'linux', 'family' => 'unix', 'architecture' => 'x86_64'];
            verifyResult(Device::info() == $expected && Device::info() == $expected, 'Wrong device info');
            break;
        case 'clipboard':
            foreach (["Hello Ω\nLine 2\n", '', 'Overwrite'] as $text) {
                verifyResult((yield Clipboard::writeText($text)) === true, 'Write text');
                verifyResult((yield Clipboard::readText()) === $text, 'Round trip');
            }
            break;
        case 'clipboard-unavailable':
            yield from expectNativeError(Clipboard::readText(...), 'No graphical clipboard');
            yield from expectNativeError(static fn() => Clipboard::writeText('unavailable'), 'No graphical clipboard');
            break;
        case 'network':
            foreach (['full', 'portal', 'none', 'failed', 'unknown', 'full'] as $m) {
                mode($m);
                if ($m === 'failed') {
                    yield from expectNativeError(Network::status(...), 'NetworkManager');
                    continue;
                }
                $online = $m !== 'none';
                $status = yield Network::status();
                verifyResult(
                    $status == [
                        'connected' => $online,
                        'internet' => $online && $m !== 'unknown',
                        'validated' => $m === 'full',
                        'metered' => $online && $m !== 'unknown' ? $m === 'portal' : null,
                        'transports' => $online ? ['wifi', 'vpn'] : [],
                    ],
                    "Network $m",
                );
            }
            break;
        case 'native-maps':
            invalidInput(static fn() => NativeMaps::open(NAN, 0));
            invalidInput(static fn() => NativeMaps::directions(0, 181));
            invalidInput(static fn() => NativeMaps::show(91, 0));
            invalidInput(static fn() => NativeMaps::search('  '));
            verifyResult((yield NativeMaps::open(51.5, -0.125, 'Test', 17)) === true, 'Map zoom');
            verifyResult((yield NativeMaps::show(51.5, -0.125)) === true, 'Map pin');
            verifyResult((yield NativeMaps::directions(51.5, -0.125)) === true, 'Map route');
            mode('failed');
            yield from expectNativeError(static fn() => NativeMaps::search('Sample'));
            mode('ok');
            verifyResult((yield NativeMaps::search('A&B + Ω')) === true, 'Map search');
            break;
        case 'force-update':
            invalidInput(static fn() => ForceUpdate::check(0));
            foreach ([43, 42, 41] as $minimum) {
                $answer = yield ForceUpdate::check($minimum);
                verifyResult(
                    $answer == ['installed' => 42, 'minimum' => $minimum, 'required' => $minimum > 42],
                    'Expected installed build 42',
                );
            }
            mode('failed');
            yield from expectNativeError(ForceUpdate::openStore(...));
            mode('ok');
            verifyResult((yield ForceUpdate::openStore()) === true, 'Update handoff');
            break;
        case 'no-update':
            yield from expectNativeError(static fn() => ForceUpdate::check(1), 'SURFACE_APP_BUILD');
            yield from expectNativeError(ForceUpdate::openStore(...), 'SURFACE_UPDATE_URL');
            break;
        case 'calendar':
            invalidInput(static fn() => Calendar::add('Bad date', 1, 1));
            mode('failed');
            yield from expectNativeError(static fn() => Calendar::show(3600));
            mode('ok');
            $event = yield Calendar::add("A\r\nATTACH:bad", 1, 3601, '123, Demo', 'Test; Ω', true);
            verifyResult($event === 'unconfirmed' && (yield Calendar::show(3600)) === true, 'Calendar handoff');
            break;
        case 'contacts':
            invalidInput(static fn() => Contacts::add('Bad', ''));
            foreach (['cancel', 'unavailable', 'timeout', 'malformed', 'large', 'ok'] as $type) {
                mode($type);
                if ($type === 'cancel') {
                    verifyResult((yield Contacts::pick()) === null, 'Cancel contacts');
                } elseif ($type === 'ok') {
                    $card = yield Contacts::pick();
                    verifyResult($card == ['name' => 'A, B; Ω', 'phone' => '+15550100'], 'Contact fields');
                } else {
                    yield from expectNativeError(Contacts::pick(...), match ($type) {
                        'malformed' => 'vCard',
                        'large' => 'too large',
                        'timeout' => 'timed out',
                        default => 'unavailable',
                    });
                }
            }
            $response = yield Contacts::add("A, B; Ω\nTEL:123", '+15550100', 'demo@example.invalid', true);
            verifyResult($response === 'unconfirmed', 'Expected editor handoff');
            break;
        case 'qr-scanner':
            mode('cancel');
            verifyResult((yield QrScanner::scan()) === null, 'Cancel scan');
            foreach (['unavailable', 'timeout', 'malformed', 'large'] as $type) {
                mode($type);
                yield from expectNativeError(QrScanner::scan(...), match ($type) {
                    'large' => 'too large',
                    'timeout' => 'timed out',
                    'unavailable' => 'unavailable',
                    default => '',
                });
            }
            mode('ok');
            verifyResult((yield QrScanner::scan()) === 'SurfacePHP', 'QR content');
            verifyResult((yield QrScanner::scan(true)) === 'SurfacePHP', 'Barcode retry');
            break;
        case 'share':
            $paths = ["$home/File Ω.txt", "$home/Other.txt"];
            invalidInput(static fn() => Share::files(['relative.txt']));
            yield from expectNativeError(static fn() => Share::files(["$home/absent"]));
            yield from expectNativeError(static fn() => Share::chooseText('Test'), 'does not report');
            yield from expectNativeError(static fn() => Share::chooseFiles($paths), 'does not report');
            mode('failed');
            yield from expectNativeError(static fn() => Share::text('Cannot deliver'));
            mode('ok');
            verifyResult((yield Share::text("Demo\n& Ω")) === true && (yield Share::files($paths)) === true, 'Handoff');
            break;
        case 'notifications':
            mode('failed');
            yield from expectNativeError(static fn() => Notifications::show('Demo', 'Unavailable'), 'rejected');
            mode('ok');
            verifyResult((yield Notifications::show('--Urgent', '<b>Test & Ω</b>')) === true, 'Notice');
            break;
        case 'background-tasks':
            invalidInput(static fn() => BackgroundTasks::schedule(0, 1));
            invalidInput(static fn() => BackgroundTasks::cancel(2147483648));
            verifyResult((yield BackgroundTasks::drain()) === [], 'Expected empty store');
            verifyResult((yield BackgroundTasks::schedule(34, 3600)) === true, 'Deferred task');
            verifyResult((yield BackgroundTasks::schedule(34, 0)) === true, 'Updated task');
            yield BackgroundTasks::schedule(7, 0);
            yield BackgroundTasks::schedule(8, 0);
            yield BackgroundTasks::cancel(8);
            yield BackgroundTasks::cancel(8);
            yield from expectNativeError(static fn() => BackgroundTasks::schedule(7, 100, str_repeat('X', 4097)));
            break;
        case 'drain':
            verifyResult((yield BackgroundTasks::drain()) === [7, 34], 'Lost or unexpected task');
            verifyResult((yield BackgroundTasks::drain()) === [], 'Duplicate delivery');
            break;
        case 'shortcuts':
            invalidInput(static fn() => Shortcuts::set('', 'Demo'));
            yield from expectNativeError(static fn() => Shortcuts::set('../bad', 'Demo'), 'invalid id');
            yield from expectNativeError(static fn() => Shortcuts::set('read', "Bad\nExec=bad"), 'invalid label');
            verifyResult((yield Shortcuts::ids()) === [], 'New shortcuts');
            verifyResult((yield Shortcuts::take()) === null, 'Unexpected shortcut');
            verifyResult((yield Shortcuts::set('read', 'Read')) === true, 'Register action');
            verifyResult((yield Shortcuts::set('read', 'Read Ω')) === true, 'Update action');
            verifyResult((yield Shortcuts::ids()) === ['read'], 'List actions');
            verifyResult((yield Shortcuts::pin('read', 'Read')) === false, 'Linux pin unavailable');
            break;
        case 'take':
            verifyResult((yield Shortcuts::take()) === 'read' && (yield Shortcuts::take()) === null, 'Single dispatch');
            break;
        case 'remove':
            verifyResult((yield Shortcuts::ids()) === ['read'], 'Persistent shortcut');
            verifyResult(
                (yield Shortcuts::remove('read')) === true && (yield Shortcuts::remove('read')) === true,
                'Remove',
            );
            verifyResult((yield Shortcuts::ids()) === [], 'Shortcut retained');
            break;
        case 'text-to-speech':
            invalidInput(static fn() => TextToSpeech::speak(''));
            invalidInput(static fn() => TextToSpeech::speak('Bad', rate: NAN));
            verifyResult((yield TextToSpeech::isSpeaking()) === false, 'Expected idle');
            mode('failed');
            verifyResult((yield TextToSpeech::speak('Fixture Ω', 'en-US', 1.2)) === true, 'Start failing engine');
            usleep(350000);
            yield from expectNativeError(TextToSpeech::isSpeaking(...), 'engine failed');
            mode('ok');
            verifyResult((yield TextToSpeech::speak('Fixture Ω', 'en-US', 1.2)) === true, 'Start engine');
            usleep(250000);
            verifyResult((yield TextToSpeech::isSpeaking()) === true, 'Engine active');
            yield from expectNativeError(static fn() => TextToSpeech::speak('Bad', 'invalid!'), 'invalid language');
            verifyResult((yield TextToSpeech::isSpeaking()) === true, 'Bad input interrupted playback');
            verifyResult((yield TextToSpeech::speak('Replacement', 'en-US', 1.2)) === true, 'Replace');
            usleep(250000);
            verifyResult((yield TextToSpeech::isSpeaking()) === true, 'Replacement unavailable');
            yield TextToSpeech::stop();
            yield TextToSpeech::stop();
            verifyResult((yield TextToSpeech::isSpeaking()) === false, 'Engine retained');
            break;
        case 'speech-crash':
        case 'speech-exit':
            mode('ok');
            yield TextToSpeech::speak('Fixture Ω', 'en-US', 1.2);
            usleep(250000);
            verifyResult((yield TextToSpeech::isSpeaking()) === true, 'Engine already gone');
            if ($name === 'speech-crash') {
                file_put_contents("$home/speaking", (string) getmypid());
                sleep(10);
                throw new LogicException('Expected the test to terminate the host');
            }
            break;
        case 'ble':
            invalidInput(static fn() => Ble::scan(-1));
            invalidInput(static fn() => Ble::connect('bad'));
            $uuid = '00001800-0000-1000-8000-00805f9b34fb';
            invalidInput(static fn() => Ble::write($uuid, $uuid, [256]));
            verifyResult((yield Ble::available()) === false, 'Unexpected Bluetooth service');
            foreach ([
                Ble::authorize(...),
                Ble::requestEnable(...),
                static fn() => Ble::scan(1),
                static fn() => Ble::connect('02:00:00:00:00:01'),
                Ble::connectedName(...),
                static fn() => Ble::read($uuid, $uuid),
                static fn() => Ble::write($uuid, $uuid, [0, 255]),
                Ble::state(...),
                Ble::disconnect(...),
            ] as $action) {
                yield from expectNativeError($action, 'missing bluetooth adapter');
            }
            verifyResult((yield Ble::available()) === false, 'Failed availability retry');
            break;
        case 'location':
            yield from expectNativeError(Location::requestEnable(...));
            yield from expectNativeError(Location::current(...));
            yield from expectNativeError(Location::current(...));
            break;
        case 'camera-unavailable':
            mode('missing');
            verifyResult((yield Camera::isAvailable()) === false, 'Camera available without FFmpeg');
            yield from expectNativeError(Camera::capture(...), 'unavailable');
            yield from expectNativeError(static fn() => Camera::capture(true), 'unavailable');
            break;
        case 'camera':
            mode('cancel');
            verifyResult((yield Camera::isAvailable()) === true, 'Missing camera fixture');
            verifyResult((yield Camera::capture()) === false, 'Cancelled capture');
            mode('no-display');
            yield from expectNativeError(Camera::capture(...), 'confirmation unavailable');
            mode('timeout');
            yield from expectNativeError(Camera::capture(...), 'confirmation timed out');
            foreach (['empty', 'invalid', 'truncated', 'capture-error'] as $type) {
                mode($type);
                yield from expectNativeError(Camera::capture(...), 'capture failed');
            }
            mode('ok');
            foreach ([false, true] as $full) {
                $path = yield Camera::capture($full);
                verifyResult(
                    is_string($path)
                    && is_file($path)
                    && dirname($path) === "$home/data/dev.surfacephp.actions"
                    && (fileperms($path) & 0777) === 0600,
                    'Invalid private JPEG path',
                );
                $size = getimagesize($path);
                verifyResult(
                    $size && $size[2] === IMAGETYPE_JPEG && $size[0] === ($full ? 800 : 640),
                    'Invalid JPEG metadata',
                );
            }
            break;
        default:
            throw new LogicException('Unknown probe');
    }
    return "$name verified";
}

$operation = getenv('SURFACE_OPERATION_PROBE');
if (!$operation || getenv('PATH') !== getenv('HOME') . '/bin' || !is_file(getenv('HOME') . '/fixture')) {
    throw new LogicException('Run through linux-actions.php with isolated services');
}
probePanel('Desktop actions', [$operation], actions(...));
