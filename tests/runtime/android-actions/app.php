<?php

declare(strict_types=1);

use Surface\App;
use Surface\BackgroundTasks\BackgroundTasks;
use Surface\Ble\Ble;
use Surface\Button;
use Surface\Camera\Camera;
use Surface\Clipboard\Clipboard;
use Surface\Column;
use Surface\ForceUpdate\ForceUpdate;
use Surface\Location\Location;
use Surface\Native;
use Surface\NativeMaps\NativeMaps;
use Surface\Network\Network;
use Surface\Nfc\Nfc;
use Surface\Notifications\Notifications;
use Surface\Permissions\Permissions;
use Surface\QrScanner\QrScanner;
use Surface\Row;
use Surface\Share\Share;
use Surface\Shortcuts\Shortcuts;
use Surface\Signal;
use Surface\Text;
use Surface\TextToSpeech\TextToSpeech;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

function action(string $key): Generator
{
    $camera = 'android.permission.CAMERA';
    $gps = 'android.permission.ACCESS_FINE_LOCATION';
    $note = static fn() => Notifications::show('Surface delivery', 'Parcel 7 ready');
    $clip = "Test Ω ✨\nSecond";
    $shortcut = 'inbox';
    switch ($key) {
        case 'Invalid':
            foreach ([
                static fn() => BackgroundTasks::schedule(1, -1),
                static fn() => BackgroundTasks::cancel(0),
                static fn() => Shortcuts::pin('', 'label'),
                static fn() => Shortcuts::remove(''),
                static fn() => ForceUpdate::check(-1),
                static fn() => NativeMaps::directions(99, 12),
                static fn() => NativeMaps::show(16, NAN),
                static fn() => NativeMaps::search(' '),
                static fn() => Ble::scan(70),
                static fn() => Nfc::write(''),
                static fn() => TextToSpeech::speak('test', rate: INF),
                static fn() => TextToSpeech::speak('  '),
            ] as $bad) {
                try {
                    $bad();
                    throw new LogicException('Invalid input accepted');
                } catch (InvalidArgumentException) {
                }
            }
            yield from expectNativeError(static fn() => Permissions::status(''), 'name required');
            yield from expectNativeError(static fn() => Permissions::request(
                'android.permission.READ_CONTACTS',
            ), 'not declared');
            yield from expectNativeError(static fn() => Notifications::show(' ', 'bad'), 'nonempty title');
            yield from expectNativeError(static fn() => Native::request('clipboard', 'writeText', [
                'text' => 3,
            ]), 'string');
            yield from expectNativeError(static fn() => Native::request('qr_scanner', 'scan', [
                'includeBarcodes' => 1,
            ]), 'boolean');
            break;
        case 'Offline':
            $net = yield Network::status();
            verifyResult(
                $net['connected'] === false
                && $net['internet'] === false
                && $net['validated'] === false
                && array_key_exists('metered', $net)
                && $net['metered'] === null
                && $net['transports'] === [],
                'Offline state',
            );
            break;
        case 'Hardware':
            verifyResult(
                (yield Camera::isAvailable()) === true && (yield Ble::available()) === true,
                'Expected emulator hardware',
            );
            verifyResult((yield Ble::state()) === 'disconnected', 'Unexpected BLE session');
            yield from expectNativeError(static fn() => Ble::connectedName(), 'Disconnected');
            verifyResult((yield Ble::disconnect()) === true, 'Disconnect');
            break;
        case 'Clipboard':
            foreach ([$clip, '', 'Replacement', $clip] as $value) {
                verifyResult(
                    (yield Clipboard::writeText($value)) === true && (yield Clipboard::readText()) === $value,
                    'Clipboard round trip',
                );
            }
            break;
        case 'Pasted':
            verifyResult((yield Clipboard::readText()) === 'Set by fixture', 'Read external clipboard');
            break;
        case 'Camera':
        case 'Allowed':
            $status = yield Permissions::status($camera);
            verifyResult(
                $status['permission'] === $camera
                && is_bool($status['shouldShowRationale'])
                && $status['granted'] === ($key === 'Allowed'),
                'Camera permission',
            );
            break;
        case 'DeniedQR':
            yield from expectNativeError(static fn() => QrScanner::scan(), 'Camera permission was denied');
            verifyResult((yield Permissions::status($camera))['shouldShowRationale'] === true, 'Denial rationale');
            break;
        case 'Decode':
        case 'Formats':
        case 'CancelQR':
        case 'PauseQR':
            $text = yield QrScanner::scan($key === 'Formats' || $key === 'PauseQR');
            verifyResult(
                $text === (in_array($key, ['Decode', 'Formats'], true) ? 'SurfacePHP-fixture-123' : null),
                'Unexpected scan result',
            );
            break;
        case 'Nfc':
            verifyResult(
                (yield Nfc::available()) === false && (yield Nfc::requestEnable()) === false,
                'Expected no NFC radio',
            );
            foreach ([
                Nfc::read(...),
                Nfc::inspect(...),
                static fn() => Nfc::inspect(true),
                static fn() => Nfc::write('Synthetic'),
            ] as $attempt) {
                yield from expectNativeError($attempt, 'NFC disabled or missing');
            }
            verifyResult((yield Nfc::cancel()) === true && (yield Nfc::cancel()) === true, 'Repeated NFC cancel');
            break;
        case 'NoGPS':
            verifyResult(
                (yield Location::current()) === false && !(yield Permissions::status($gps))['granted'],
                'Location denial',
            );
            break;
        case 'NoService':
            yield from expectNativeError(Location::current(...), 'Location services are disabled');
            break;
        case 'Settings':
        case 'Enabled':
            verifyResult((yield Location::requestEnable()) === ($key === 'Enabled'), 'GPS toggle result');
            break;
        case 'Position':
            $fix = yield Location::current();
            verifyResult(
                is_array($fix)
                && abs($fix['latitude'] - 52.52) < 0.001
                && abs($fix['longitude'] - 13.405) < 0.001
                && ($fix['accuracy'] === null || $fix['accuracy'] >= 0)
                && abs(time() - ($fix['timestamp'] / 1000)) < 120,
                'Missing synthetic GPS fix',
            );
            break;
        case 'Deny':
        case 'Notify':
            verifyResult((yield $note()) === ($key === 'Notify'), 'Notification permission');
            break;
        case 'Plan':
            verifyResult(
                (yield BackgroundTasks::schedule(318, 600, 'Original'))
                && yield BackgroundTasks::schedule(318, 420, 'Replacement'),
                'Schedule job',
            );
            break;
        case 'Cancel':
            verifyResult(
                (yield BackgroundTasks::cancel(318))
                && (yield BackgroundTasks::cancel(318))
                && (yield BackgroundTasks::drain()) === [],
                'Repeated cancel',
            );
            break;
        case 'Set':
            verifyResult(
                (yield Shortcuts::set($shortcut, 'Unread'))
                && (yield Shortcuts::set($shortcut, 'Inbox'))
                && (yield Shortcuts::ids()) === [$shortcut],
                'Shortcut replacement',
            );
            break;
        case 'Pin':
            verifyResult((yield Shortcuts::pin($shortcut, 'Inbox')) === true, 'Pin request');
            break;
        case 'Take':
            verifyResult(
                (yield Shortcuts::take()) === $shortcut && (yield Shortcuts::take()) === null,
                'One shortcut launch',
            );
            break;
        case 'Empty':
            verifyResult(
                (yield Shortcuts::take()) === null && (yield Shortcuts::ids()) === [$shortcut],
                'Shortcut state',
            );
            break;
        case 'Remove':
            verifyResult(
                (yield Shortcuts::remove($shortcut))
                && (yield Shortcuts::remove($shortcut))
                && (yield Shortcuts::ids()) === [],
                'Remove dynamic shortcut',
            );
            break;
        case 'Share':
            verifyResult((yield Share::text('Surface chooser test')) === true, 'Share intent');
            break;
        case 'Store':
            $v = yield ForceUpdate::check(1);
            verifyResult(
                !(yield ForceUpdate::check($v['installed']))['required']
                && (yield ForceUpdate::check($v['installed'] + 1))['required'],
                'Update threshold',
            );
            verifyResult((yield ForceUpdate::openStore()) === true, 'Store handoff');
            break;
        case 'Show':
        case 'Directions':
        case 'Search':
            $handoff = yield match ($key) {
                'Show' => NativeMaps::show(48.85837, 2.29448, 'Tour Eiffel'),
                'Directions' => NativeMaps::directions(48.85837, 2.29448),
                'Search' => NativeMaps::search('A & B'),
            };
            verifyResult($handoff === true, 'Map handoff');
            break;
        case 'Reject':
            yield from expectNativeError(static fn() => TextToSpeech::speak(
                'Fixture',
                'fr-FR',
            ), 'Language unavailable');
            break;
        case 'Speak':
            verifyResult((yield TextToSpeech::speak('Fixture', 'en-US', 1.2)) === true, 'Voice request rejected');
            break;
        case 'Speaking':
        case 'Silent':
            verifyResult((yield TextToSpeech::isSpeaking()) === ($key === 'Speaking'), 'TTS state');
            break;
        case 'Stop':
            verifyResult(
                (yield TextToSpeech::stop()) && (yield TextToSpeech::stop()) && !yield TextToSpeech::isSpeaking(),
                'Repeated voice stop',
            );
            break;
        default:
            throw new LogicException('Unknown action');
    }
    return "$key verified";
}

$groups = [
    'Device' => [
        'Invalid',
        'Offline',
        'Hardware',
        'Clipboard',
        'Pasted',
        'Nfc',
        'Camera',
        'DeniedQR',
        'Allowed',
        'Decode',
        'Formats',
        'CancelQR',
        'PauseQR',
    ],
    'System' => [
        'NoGPS',
        'NoService',
        'Settings',
        'Enabled',
        'Position',
        'Deny',
        'Notify',
        'Plan',
        'Cancel',
        'Share',
        'Store',
        'Show',
        'Directions',
        'Search',
    ],
    'Home' => ['Set', 'Empty', 'Pin', 'Take', 'Remove', 'Reject', 'Speak', 'Speaking', 'Silent', 'Stop'],
];
$page = new Signal('Device', key: false);
$result = new Signal('Ready', key: false);
$start = static function (string $name) use ($result): void {
    if ($result->value !== 'Working') {
        $result->value = 'Working';
        stepProbe(action($name), $result);
    }
};
App::run(
    static fn() => new Column(
        'probe',
        [
            new Row('nav', array_map(static fn($label) => new Button("nav-$label", $label, static fn() => $page->set(
                $label,
            )), array_keys($groups)), spacing: 8),
            new Text('result', $result->value, fontSize: 18),
            ...array_map(
                static fn($label) => new Button(
                    "action-$label",
                    $label,
                    static fn() => $start($label),
                    disabled: $result->value === 'Working',
                ),
                $groups[$page->value],
            ),
        ],
        padding: 10,
        spacing: 5,
    ),
    'Android actions',
);
