<?php

declare(strict_types=1);

require_once getenv('SURFACE_AUTOLOAD') ?: dirname(__DIR__, 2).'/autoload.php';
require_once __DIR__.'/vendor/autoload.php';

require_once __DIR__.'/Servers.php';

use Surface\{App, Button, Column, Icon, Input, Nsh, Row, Signal, Storage, Text};
use Surface\Network\Network;
use Surface\Clipboard\Clipboard;
use Surface\Device\Device;
use Surface\QrScanner\QrScanner;

$versionFile = __DIR__.'/vendor/surface-version.txt';
define('SURFACE_GO_VERSION', is_file($versionFile) ? trim(file_get_contents($versionFile)) : 'dev');
$storage = new Storage('surface-go');
$preferences = [];
try {
    $preferences = $storage->exists('preferences.json') ? $storage->readJson('preferences.json') : [];
} catch (Throwable) {}
$theme = new Signal(in_array($preferences['theme'] ?? '', ['system', 'light', 'dark'], true) ? $preferences['theme'] : 'system', key: false);
$pinned = new Signal(Servers::history($preferences['pinned'] ?? []), key: false);
$recent = new Signal(Servers::history($preferences['recent'] ?? [], $pinned->get()), key: false);
$page = new Signal('home', key: false);
$manual = new Signal(false, key: false);
$address = new Signal(Servers::USB, key: false);
$token = new Signal('', key: false);
$status = new Signal('', key: false);
$scanning = new Signal(false, key: false);
$pairingRevision = new Signal(0, key: false);
$confirm = new Signal(false, key: false);
$network = new Signal('Check the active network on this device.', key: false);
$device = new Signal('', key: false);
$save = static function () use ($storage, $theme, $recent, $pinned, $status): void {
    try {
        $storage->writeJson('preferences.json', ['theme' => $theme->get(), 'recent' => $recent->get(), 'pinned' => $pinned->get()]);
    } catch (Throwable $error) {
        $status->set($error->getMessage());
    }
};
App::colorScheme($theme->get() === 'system' ? null : $theme->get());

$navigate = static function (string $target, ?string $server = null) use ($page, $manual, $token, $address, $status, $confirm, $scanning, $pairingRevision): void {
    ++$pairingRevision->value;
    $scanning->set(false);
    $page->set($target);
    $manual->set($server !== null);
    $address->set($server ?? Servers::USB);
    $token->set('');
    $status->set('');
    $confirm->set(false);
};
$connect = static function () use ($address, $token, $recent, $pinned, $status, $save, $navigate, $pairingRevision): void {
    ++$pairingRevision->value;
    try {
        $server = Servers::normalize($address->get());
        App::connectPreview($server, trim($token->get(), " \r\n\t"), showHome: true);
        $recent->set(Servers::history([$server, ...$recent->get()], $pinned->get()));
        $navigate('home');
        $save();
    } catch (Throwable $error) {
        $token->set('');
        $status->set($error->getMessage());
    }
};
$scan = static function () use ($address, $token, $status, $scanning, $connect, $pairingRevision): void {
    if ($scanning->get()) {
        return;
    }
    $revision = ++$pairingRevision->value;
    $scanning->set(true);
    $status->set('');
    try {
        QrScanner::scan()->then(
            static function (?string $code) use ($address, $token, $status, $scanning, $connect, $revision, $pairingRevision): void {
                if ($revision !== $pairingRevision->value) {
                    return;
                }
                $scanning->set(false);
                if ($code === null) {
                    return;
                }
                try {
                    [$server, $secret] = Servers::pairing($code);
                    $address->set($server);
                    $token->set($secret);
                    $connect();
                } catch (Throwable $error) {
                    $status->set($error->getMessage());
                }
            },
            static function (Throwable $error) use ($status, $scanning, $revision, $pairingRevision): void {
                if ($revision !== $pairingRevision->value) {
                    return;
                }
                $scanning->set(false);
                $status->set($error->getMessage());
            },
        );
    } catch (Throwable $error) {
        $scanning->set(false);
        $status->set($error->getMessage());
    }
};

$check = static function () use ($network, $device): void {
    try {
        $info = Device::info();
        $device->set($info['platform'].' / '.$info['architecture']);
    } catch (Throwable) {
        $device->set('');
    }
    $network->set('Checking...');
    $failed = static fn () => $network->set('Network information unavailable. Try USB or check device settings.');
    try {
        Network::status()->then(static function ($result) use ($network): void {
            $types = implode(', ', $result['transports'] ?? []);
            $network->set(($result['connected'] ?? false)
                ? 'Connected'.($types ? ' via '.$types : '').'. Check that your computer is on the same network.'
                : 'No active network. Join Wi-Fi or use Android USB.');
        }, $failed);
    } catch (Throwable) {
        $failed();
    }
};
$editAddress = static function (string $url) use ($address, $token, $pairingRevision): void {
    if ($url !== $address->get()) {
        ++$pairingRevision->value;
        $token->set('');
        $address->set($url);
    }
};
$editToken = static function (string $value) use ($token, $pairingRevision): void {
    if ($value !== $token->get()) {
        ++$pairingRevision->value;
        $token->set($value);
    }
};
$paste = static function () use ($token, $status, $pairingRevision): void {
    $revision = ++$pairingRevision->value;
    $failed = static function () use ($status, $revision, $pairingRevision): void {
        if ($revision === $pairingRevision->value) {
            $status->set('Cannot read the clipboard. Enter the token manually.');
        }
    };
    try {
        Clipboard::readText()->then(static function ($value) use ($revision, $pairingRevision, $token, $status): void {
            if ($revision !== $pairingRevision->value) {
                return;
            }
            $value = is_string($value) ? trim($value, " \r\n\t") : '';
            if (!preg_match('/\A[A-Za-z0-9_-]{43}\z/', $value)) {
                $status->set('Copy the 43-character token from your terminal first.');
                return;
            }
            $status->set('');
            $token->set($value);
        }, $failed);
    } catch (Throwable) {
        $failed();
    }
};

$buttonStyle = 'h-12 w-full rounded-xl items-center justify-center font-semibold';
$cardStyle = 'w-full rounded-2xl bg-muted p-4 gap-3';
$fieldStyle = 'h-12 w-full rounded-xl px-3 border border-input bg-background';
$primary = "$buttonStyle bg-[#64f5c1] text-[#10232a]";
$mark = 'M6 34L74 0L118 22L86 38L68 29L36 45V53L68 69L50 78L6 56Z M114 86L46 120L2 98L34 82L52 91L84 75V67L52 51L70 42L114 64Z';

App::run(static function () use ($page, $manual, $address, $token, $recent, $pinned, $theme, $status, $scanning, $connect, $scan, $save, $buttonStyle, $cardStyle, $fieldStyle, $primary, $mark, $navigate, $confirm, $network, $device, $check, $paste, $editAddress, $editToken): Column {
    $home = $page->get() === 'home';
    // Leave the initial screen subscription to the paired app so it receives dimensions.
    $sections = [];
    if ($home && $manual->get()) {
        $sections[] = new Text('manual-title', 'Connect manually', class: 'text-3xl font-semibold');
        $sections[] = new Column('manual-card', [
            new Text('address-label', 'Server address', class: 'text-sm font-medium'),
            new Input('address', $address->get(), $editAddress, placeholder: 'http://192.168.1.10:8765', class: $fieldStyle),
            new Text('token-label', 'Pairing token', class: 'text-sm font-medium'),
            new Row('token-controls', [
                new Input('token', $token->get(), $editToken, placeholder: 'Enter token',
                    class: 'flex-1 h-12 rounded-xl px-3 border border-input bg-background', masked: true),
                new Button('paste', 'Paste', $paste, class: 'h-12 px-3 rounded-xl bg-background items-center justify-center font-semibold'),
            ], class: 'gap-2 items-center'),
            new Button('connect', 'Connect', $connect, class: $primary),
            new Button('manual-back', 'Back to Home', static fn () => $navigate('home'), class: $buttonStyle),
        ], class: $cardStyle);
        $sections[] = new Text('manual-hint', 'Use the credentials printed by surface go. Pair only on trusted networks. HTTP traffic is unencrypted.', class: 'text-sm text-muted-foreground');
    } elseif ($home) {
        $sections[] = new Text('connect-title', 'Development server', class: 'text-2xl font-semibold');
        $sections[] = new Column('connect-card', [
            new Text('connect-description', 'Run in your project folder', class: 'text-sm text-slate-300'),
            new Text('command', '$ surface go .', class: 'font-mono text-xl font-semibold text-emerald-300'),
            new Button('scan', $scanning->get() ? 'Opening camera...' : 'Scan QR code', $scan,
                disabled: $scanning->get(), class: $primary),
            new Button('manual-toggle', 'Enter server manually',
                static fn () => $navigate('home', $address->get()), class: "$buttonStyle text-white bg-[#263642]"),
        ], class: 'w-full rounded-2xl bg-[#111c25] p-4 gap-3');
        foreach (['pinned' => $pinned->get(), 'recent' => $recent->get()] as $group => $servers) {
            $fixed = $group === 'pinned';
            if ($fixed && !$servers) {
                continue;
            }
            $sections[] = new Text("$group-title", $fixed ? 'Pinned' : 'Recently opened', class: 'text-xl font-semibold');
            if (!$servers) {
                $sections[] = new Text('recent-empty', $fixed ? 'No other recent servers.' : 'Your servers will appear here after you connect.', class: 'text-sm text-muted-foreground');
            }
            foreach ($servers as $index => $server) {
                $key = "$group-$index";
                $toggle = static function () use ($fixed, $server, $pinned, $recent, $save, $status): void {
                    if (!$fixed && count($pinned->get()) >= Servers::LIMIT) {
                        $status->set('Unpin a server to make room for another.');
                        return;
                    }
                    $status->set('');
                    $from = $fixed ? $pinned : $recent;
                    $to = $fixed ? $recent : $pinned;
                    $from->set(Servers::history($from->get(), [$server]));
                    $to->set(Servers::history([$server, ...$to->get()]));
                    $save();
                };
                $sections[] = new Row("$key-row", [
                    new Button($key, substr($server, 7), static fn () => $navigate('home', $server),
                        class: 'flex-1 h-12 justify-center px-3 font-medium text-sm'),
                    new Button("$key-pin", $fixed ? 'Unpin' : 'Pin', $toggle, class: 'h-12 px-4 items-center justify-center font-semibold'),
                ], class: 'w-full rounded-xl bg-muted items-center');
            }
        }
        $sections[] = new Button('help', 'Wi-Fi and USB setup', static fn () => $navigate('tools'), class: "$buttonStyle border border-border");
    } elseif ($page->get() === 'tools') {
        $sections[] = new Text('tools-title', 'Connection tools', class: 'text-2xl font-semibold');
        $sections[] = new Column('network-card', [
            new Text('network-title', 'Network', class: 'text-lg font-semibold'),
            new Text('network-state', $network->get(), class: 'text-sm text-muted-foreground'),
            ...($device->get() !== '' ? [new Text('device', $device->get(), class: 'text-sm font-mono')] : []),
            new Button('check', 'Check connection', $check, disabled: $network->get() === 'Checking...', class: "$buttonStyle bg-background"),
        ], class: $cardStyle);
        $sections[] = new Text('usb-title', 'Android USB', class: 'text-lg font-semibold');
        $sections[] = new Text('usb-info', 'Enable USB debugging, plug in your phone and run:', class: 'text-sm text-muted-foreground');
        $sections[] = new Column('usb-command', [
            new Text('reverse', 'adb reverse tcp:8765 tcp:8765', class: 'font-mono text-sm text-emerald-300'),
            new Text('start', 'surface go .', class: 'font-mono text-sm text-emerald-300'),
        ], class: 'p-4 gap-2 rounded-xl bg-[#111c25]');
        $sections[] = new Button('usb-connect', 'Use USB address', static fn () => $navigate('home', Servers::USB), class: $primary);
        $sections[] = new Text('wifi-title', 'Trusted Wi-Fi', class: 'text-lg font-semibold');
        $sections[] = new Text('wifi-info', 'Join the same Wi-Fi as your computer. Replace <LAN-IP> with its local IP, then scan the QR code from Home.', class: 'text-sm text-muted-foreground');
        $sections[] = new Text('wifi-command', 'surface go . --host <LAN-IP>', class: 'p-4 rounded-xl bg-[#111c25] font-mono text-sm text-emerald-300');
    } else {
        $choices = [];
        foreach (['system' => 'System', 'light' => 'Light', 'dark' => 'Dark'] as $value => $label) {
            $choices[] = new Button("theme-$value", $label, static function () use ($theme, $value, $save): void {
                $theme->set($value);
                App::colorScheme($value === 'system' ? null : $value);
                $save();
            }, class: 'flex-1 h-11 rounded-lg items-center justify-center '.($theme->get() === $value ? 'bg-primary text-primary-foreground' : 'bg-secondary text-secondary-foreground'));
        }
        $sections[] = new Text('settings-title', 'Settings', class: 'text-3xl font-semibold');
        $sections[] = new Column('appearance-card', [
            new Text('appearance-title', 'Appearance', class: 'text-lg font-semibold'),
            new Text('appearance-description', 'Choose the theme of the development client.', class: 'text-sm text-muted-foreground'),
            new Row('theme-choices', $choices, class: 'gap-2'),
        ], class: $cardStyle);
        $sections[] = new Column('history-settings', [
            new Text('history-title', 'Project history', class: 'text-lg font-semibold'),
            new Text('history-description', 'Tokens are never saved. Clearing recent servers keeps your pins.', class: 'text-sm text-muted-foreground'),
            new Button('clear-history', $confirm->get() ? 'Confirm clear' : 'Clear recent servers', static function () use ($recent, $save, $confirm): void {
                if (!$confirm->get()) {
                    $confirm->set(true);
                    return;
                }
                $recent->set([]);
                $confirm->set(false);
                $save();
            }, disabled: $recent->get() === [], class: "$buttonStyle bg-background ".($confirm->get() ? 'text-destructive' : 'text-foreground')),
            ...($confirm->get() ? [new Button('cancel-clear', 'Cancel', static fn () => $confirm->set(false), class: $buttonStyle)] : []),
        ], class: $cardStyle);
        $sections[] = new Column('about-card', [
            new Text('about-title', 'About Surface Go', class: 'text-lg font-semibold'),
            new Text('about-version', 'Version '.SURFACE_GO_VERSION.' • Public preview', class: 'text-sm text-muted-foreground'),
            new Text('about-runtime', 'PHP + native NSH renderer', class: 'text-sm'),
            new Text('about-plugins', 'Native plugin availability depends on your platform.', class: 'text-sm'),
            new Text('about-connection', 'Local connections use HTTP. Pair only with a trusted development server.', class: 'text-xs text-muted-foreground'),
        ], class: $cardStyle);
    }
    if ($status->get() !== '') {
        array_splice($sections, $home && !$manual->get() ? 2 : 1, 0, [
            new Text('status', $status->get(), class: 'text-sm text-destructive'),
        ]);
    }
    $tabs = [];
    foreach (['home' => 'Home', 'tools' => 'Tools', 'settings' => 'Settings'] as $id => $label) {
        $tabs[] = new Button("nav-$id", $label, static fn () => $navigate($id),
            class: 'flex-1 h-12 rounded-xl items-center justify-center '.($page->get() === $id
                ? 'bg-muted text-foreground font-semibold' : 'text-muted-foreground'));
    }
    return new Column('surface-go', [
        new Row('header', [
            new Column('logo', [new Icon('mark', $mark, 25, 120, class: 'text-[#64f5c1]')], class: 'w-10 h-10 rounded-xl bg-[#111c25] items-center justify-center'),
            new Text('title', 'Surface Go', class: 'flex-1 text-xl font-semibold'),
            new Text('version', 'v'.SURFACE_GO_VERSION, class: 'text-xs font-mono text-muted-foreground'),
        ], class: 'px-5 py-3 gap-3 items-center border-b border-border'),
        new Nsh($manual->get() ? 'manual-scroll' : $page->get().'-scroll', 'Scroll', children: [
            new Column('page-content', $sections, class: 'w-full gap-4 p-5'),
        ], class: 'flex-1 min-h-0 w-full'),
        new Row('navigation', $tabs, class: 'w-full px-4 py-3 gap-2 border-t border-border bg-background'),
    ], class: 'flex-1 w-full bg-background text-foreground');
}, 'Surface Go', 480, 800, avoidKeyboard: true);
