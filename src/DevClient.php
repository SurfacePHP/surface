<?php

declare(strict_types=1);

namespace Surface;

use InvalidArgumentException;
use Throwable;

/** @internal The mobile builder supplies the installed plugin list, never the preview server. */
final class DevClient
{
    private const MARK = 'M6 34L74 0L118 22L86 38L68 29L36 45V53L68 69L50 78L6 56Z M114 86L46 120L2 98L34 82L52 91L84 75V67L52 51L70 42L114 64Z';
    private const QR =
        'M1 1H8V3H3V8H1Z M16 1H23V8H21V3H16Z M1 16H3V21H8V23H1Z M21 16H23V23H16V21H21Z '
            . 'M5 5H11V11H5Z M7 7V9H9V7Z M13 5H19V11H13Z M15 7V9H17V7Z M5 13H11V19H5Z M7 15V17H9V15Z '
            . 'M13 13H16V16H13Z M17 13H19V15H17Z M13 17H15V19H13Z M16 16H19V19H16Z';

    /** @return array{string, string} */
    public static function pairing(#[\SensitiveParameter] string $code): array
    {
        if (!str_starts_with($code, 'surfacego://connect?') || strlen($code) > 2048) {
            throw new InvalidArgumentException('Scan the pairing code printed by surface dev.');
        }
        $fields = [];
        foreach (explode('&', substr($code, strlen('surfacego://connect?')), 3) as $field) {
            $pair = explode('=', $field, 2);
            if (count($pair) !== 2 || !in_array($pair[0], ['server', 'token'], true) || isset($fields[$pair[0]])) {
                throw new InvalidArgumentException('Invalid pairing code.');
            }
            $fields[$pair[0]] = urldecode($pair[1]);
        }
        if (!isset($fields['server'], $fields['token']) || preg_match('/[\x00-\x20\x7f]/', $fields['server'])) {
            throw new InvalidArgumentException('Invalid pairing code.');
        }
        PreviewAddress::endpoint($fields['server'], $fields['token']);
        return [$fields['server'], $fields['token']];
    }

    /** @param array<string, list<string>|null> $installed */
    public static function run(string $label, array $installed): void
    {
        $address = new Signal('http://127.0.0.1:8765', key: false);
        $token = new Signal('', key: false);
        $message = new Signal('', key: false);
        $scanning = new Signal(false, key: false);
        $page = new Signal('home', key: false);
        $generation = 0;
        $navigate = static function (string $target) use ($page, $message, $token, $scanning, &$generation): void {
            ++$generation;
            $scanning->set(false);
            $token->set('');
            $message->set('');
            $page->set($target);
        };
        $fail = static function (Throwable $error) use ($message, $scanning): void {
            $scanning->set(false);
            $message->set($error->getMessage());
        };
        $connect = static function () use ($address, $token, $navigate, $installed, $fail): void {
            try {
                App::connectPreview(
                    $address->get(),
                    trim($token->get(), " \r\n\t"),
                    showHome: true,
                    plugins: new PreviewPlugins($installed),
                );
                $navigate('home');
            } catch (Throwable $error) {
                $fail($error);
            }
        };
        $scan = static function () use ($address, $token, $message, $scanning, $fail, $page, &$generation): void {
            if ($scanning->get()) {
                return;
            }
            $scanning->set(true);
            $message->set('');
            $scanId = ++$generation;
            $failed = static function (Throwable $error) use ($scanId, &$generation, $fail): void {
                if ($scanId === $generation) {
                    $fail($error);
                }
            };
            try {
                Native::request('qr_scanner', 'scan', [
                    'includeBarcodes' => false,
                ])->then(static function (?string $code) use (
                    $address,
                    $token,
                    $scanning,
                    $fail,
                    $page,
                    $scanId,
                    &$generation,
                ): void {
                    if ($scanId !== $generation) {
                        return;
                    }
                    $scanning->set(false);
                    if ($code === null) {
                        return;
                    }
                    try {
                        [$url, $secret] = self::pairing($code);
                        $address->set($url);
                        $token->set($secret);
                        $page->set('confirm');
                    } catch (Throwable $error) {
                        $fail($error);
                    }
                }, $failed);
            } catch (Throwable $error) {
                $failed($error);
            }
        };
        App::run(
            static function () use (
                $label,
                $address,
                $token,
                $message,
                $scanning,
                $connect,
                $scan,
                $installed,
                $page,
                $navigate,
            ): Column {
                $field = 'h-12 w-full rounded-xl px-3 border border-input bg-background';
                $button = 'h-12 w-full rounded-xl items-center justify-center font-semibold';
                $primary = "$button bg-[#64f5c1] text-slate-900";
                $title = 'text-2xl font-semibold';
                $hint = 'text-sm text-muted-foreground';
                $current = $page->get();
                $nodes = [];
                if ($current === 'home') {
                    $nodes[] = new Text('dev-title', $label, class: $title);
                    $card = [
                        new Text('dev-description', 'Run in your project folder', class: 'text-sm text-slate-300'),
                        new Text(
                            'dev-command',
                            '$ surface dev .',
                            class: 'font-mono text-xl font-semibold text-emerald-300',
                        ),
                    ];
                    $hasScanner = array_key_exists('qr_scanner', $installed);
                    if ($hasScanner) {
                        $card[] = new Nsh(
                            'dev-scan',
                            'Button',
                            attributes: ['accessibilityLabel' => 'Scan QR code', 'disabled' => $scanning->get()],
                            children: [
                                new Icon('dev-qr-icon', self::QR, 21, class: 'text-[#10232a]'),
                                new Text(
                                    'dev-qr-label',
                                    $scanning->get() ? 'Opening camera...' : 'Scan QR code',
                                    class: 'font-semibold text-slate-900',
                                ),
                            ],
                            class: "$primary flex-row gap-2",
                            handlers: ['press' => $scan],
                        );
                    }
                    $card[] = new Button(
                        'dev-manual',
                        'Enter server manually',
                        static fn() => $navigate('manual'),
                        disabled: $scanning->get(),
                        class: $hasScanner ? "$button bg-[#263642] text-white" : $primary,
                    );
                    $nodes[] = new Column('dev-server-card', $card, class: 'w-full rounded-2xl bg-[#111c25] p-4 gap-3');
                    $nodes[] = new Text('dev-tools', 'Development tools', class: 'text-xl font-semibold');
                    $nodes[] = new Button(
                        'dev-plugins',
                        'Native plugins  ·  ' . count($installed),
                        static fn() => $navigate('plugins'),
                        class: "$button bg-muted text-foreground",
                    );
                    $nodes[] = new Button(
                        'dev-setup',
                        'Wi-Fi and USB setup',
                        static fn() => $navigate('setup'),
                        class: "$button border border-border text-foreground",
                    );
                } elseif ($current === 'plugins') {
                    $nodes[] = new Text('dev-title', 'Native plugins', class: $title);
                    $names = array_keys($installed);
                    sort($names, SORT_STRING);
                    $nodes[] = new Text('dev-info', count($names) . ' available in this build', class: $hint);
                    foreach ($names as $index => $name) {
                        $nodes[] = new Text("dev-plugin-$index", $name, class: 'font-mono text-sm');
                    }
                } elseif ($current === 'setup') {
                    $nodes[] = new Text('dev-title', 'Wi-Fi and USB setup', class: $title);
                    $command = 'w-full rounded-xl bg-[#111c25] p-3 font-mono text-sm text-emerald-300';
                    $nodes[] = new Text('dev-wifi', 'Trusted Wi-Fi', class: 'text-lg font-semibold');
                    $nodes[] = new Text(
                        'dev-wifi-help',
                        'Join the same Wi-Fi network and use your computer’s local IP address.',
                        class: $hint,
                    );
                    $nodes[] = new Text('dev-host', 'surface dev . --host <LAN-IP>', class: $command);
                    $nodes[] = new Text('dev-usb', 'Android USB', class: 'text-lg font-semibold');
                    $nodes[] = new Text(
                        'dev-usb-help',
                        'Enable USB debugging and connect your phone to your computer.',
                        class: $hint,
                    );
                    $nodes[] = new Text('dev-reverse', "adb reverse tcp:8765 tcp:8765\nsurface dev .", class: $command);
                    $nodes[] = new Button(
                        'dev-local',
                        'Use USB address',
                        static function () use ($address, $navigate): void {
                            $address->set('http://127.0.0.1:8765');
                            $navigate('manual');
                        },
                        class: $primary,
                    );
                } else {
                    $confirm = $current === 'confirm';
                    $nodes[] = new Text(
                        'dev-title',
                        $confirm ? 'Confirm connection' : 'Connect manually',
                        class: $title,
                    );
                    $nodes[] = new Column(
                        'dev-form',
                        [
                            new Text('dev-server-label', 'Server address', class: 'text-sm font-medium'),
                            new Input(
                                'dev-server',
                                $address->get(),
                                static function (string $url) use ($address, $token): void {
                                    if ($url !== $address->get()) {
                                        $token->set('');
                                        $address->set($url);
                                    }
                                },
                                class: $field,
                            ),
                            new Text('dev-token-label', 'Pairing token', class: 'text-sm font-medium'),
                            new Input(
                                'dev-token',
                                $token->get(),
                                $token->set(...),
                                placeholder: 'Enter token',
                                class: $field,
                                masked: true,
                            ),
                            new Button('dev-connect', 'Connect', $connect, class: $primary),
                        ],
                        class: 'w-full rounded-2xl bg-muted p-4 gap-3',
                    );
                }
                if ($message->get() !== '') {
                    $nodes[] = new Text('dev-message', $message->get(), class: 'text-destructive');
                }
                if ($current !== 'plugins') {
                    $nodes[] = new Text(
                        'dev-help',
                        'Connect only to a trusted server. HTTP traffic is not encrypted.',
                        class: $hint,
                    );
                }
                $header = [
                    new Column(
                        'dev-logo',
                        [new Icon('dev-mark', self::MARK, 25, 120, class: 'text-[#64f5c1]')],
                        class: 'w-10 h-10 rounded-xl bg-[#111c25] items-center justify-center',
                    ),
                    new Text('dev-brand', 'Dev Client', class: 'flex-1 text-xl font-semibold'),
                ];
                if ($current !== 'home') {
                    $header[] = new Button(
                        'dev-back',
                        'Home',
                        static fn() => $navigate('home'),
                        class: 'h-11 rounded-xl px-4 bg-muted items-center justify-center font-semibold',
                    );
                }
                return new Column(
                    'dev-client',
                    [
                        new Row('dev-header', $header, class: 'px-5 py-3 gap-3 items-center border-b border-border'),
                        new Nsh(
                            "dev-$current-scroll",
                            'Scroll',
                            children: [
                                new Column('dev-content', $nodes, class: 'w-full gap-4 p-5'),
                            ],
                            class: 'flex-1 min-h-0 w-full',
                        ),
                    ],
                    class: 'flex-1 w-full bg-background text-foreground',
                );
            },
            title: $label,
            width: 420,
            height: 800,
            avoidKeyboard: true,
        );
    }
}
