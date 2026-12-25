<?php

declare(strict_types=1);

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

use Surface\App;
use Surface\BackgroundTasks\BackgroundTasks;
use Surface\Biometrics\Biometrics;
use Surface\Ble\Ble;
use Surface\Button;
use Surface\Camera\Camera;
use Surface\Column;
use Surface\ForceUpdate\ForceUpdate;
use Surface\Haptics\Haptics;
use Surface\Location\Location;
use Surface\NativeMaps\NativeMaps;
use Surface\NativePluginException;
use Surface\Nfc\Nfc;
use Surface\Permissions\Permissions;
use Surface\QrScanner\QrScanner;
use Surface\Row;
use Surface\Share\Share;
use Surface\Shortcuts\Shortcuts;
use Surface\Signal;
use Surface\Text;

function checkAction(string $id, Signal $devices, Signal $page, Signal $photos): Generator
{
    switch ($id) {
        case 'permission':
            $result = yield Permissions::request('android.permission.CAMERA');
            return $result['granted'] ? 'Камера разрешена' : 'Нет доступа к камере';
        case 'camera':
            if (!(yield Permissions::request('android.permission.CAMERA'))['granted']) {
                return 'Нет доступа к камере';
            }
            $path = yield Camera::capture(fullResolution: true);
            if (!$path) {
                return 'Съёмка отменена';
            }
            $files = $photos->value;
            if (count($files) === 2) {
                unlink(array_shift($files));
            }
            $photos->value = [...$files, $path];
            return sprintf('JPEG: %d КБ. Снимков: %d', ceil(filesize($path) / 1024), count($photos->value));
        case 'bio':
            if (!yield Biometrics::isAvailable()) {
                return 'Нет доступной биометрии';
            }
            $authenticated = yield Biometrics::authenticate('Surface Checks');
            return $authenticated ? 'Личность подтверждена' : 'Отменено';
        case 'gps':
            $point = yield Location::current();
            return $point ? sprintf('Координаты получены. Точность: %s м', $point['accuracy'] ?? '?') : 'Нет координат';
        case 'qr':
            $code = yield QrScanner::scan(includeBarcodes: true);
            return $code === null ? 'Отменено' : 'Код прочитан: ' . strlen($code) . ' байт';
        case 'vibrate':
            $sent = yield Haptics::vibrate(350);
            return $sent ? 'Вибрация: 350 мс' : 'Нет вибромотора';
        case 'weak':
        case 'strong':
            $level = $id === 'weak' ? 45 : 255;
            $sent = yield Haptics::vibrate(350, $level);
            return $sent ? "Амплитуда: $level" : 'Регулировка недоступна';
        case 'text':
            yield Share::text('SurfacePHP');
            return 'Открыто меню отправки';
        case 'files':
            if ($photos->value === []) {
                return 'Сначала сделай 1–2 фото';
            }
            yield Share::files($photos->value);
            return 'Открыто меню отправки фото';
        case 'clear':
            foreach ($photos->value as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            $photos->value = [];
            return 'Снимки этой сессии удалены';
        case 'embedded':
            yield NativeMaps::open(48.858_37, 2.294_48, 'Tour Eiffel');
            return 'Карта открыта в приложении';
        case 'map':
            yield NativeMaps::show(48.858_37, 2.294_48, 'Tour Eiffel');
            return 'Открыта карта Парижа';
        case 'version':
            $fixture = __DIR__ . '/vendor/surface-test-build.txt';
            $build = is_file($fixture) ? (int) file_get_contents($fixture) : (yield ForceUpdate::check(1))['installed'];
            $v = yield ForceUpdate::check($build + 1);
            if ($build < 1 || $v['installed'] !== $build || $v['minimum'] !== ($build + 1) || $v['required'] !== true) {
                throw new RuntimeException('Неверное сравнение версий');
            }
            return 'Нужно обновление: ' . $build . ' < ' . $v['minimum'];
        case 'store':
            yield ForceUpdate::openStore();
            return 'Тестовый APK не опубликован в магазине';
        case 'set':
            $added = yield Shortcuts::set('probe', 'Проверка');
            return $added ? 'Зажми иконку → Проверка' : 'Не удалось добавить';
        case 'pin':
            $requested = yield Shortcuts::pin('probe', 'Проверка');
            return $requested ? 'Запрос отправлен. Проверь рабочий стол' : 'Закрепление недоступно';
        case 'take':
            return (yield Shortcuts::take()) === 'probe' ? 'Запуск через ярлык подтверждён' : 'Нет нового запуска';
        case 'remove':
            yield Shortcuts::remove('probe');
            return 'Ярлык удалён';
        case 'job':
            yield Permissions::request('android.permission.POST_NOTIFICATIONS');
            $scheduled = yield BackgroundTasks::schedule(71, 10, 'Surface Checks', 'Задача 71 выполнена');
            return $scheduled ? 'Задача 71: сверни приложение на 15 с' : 'Не запланирована';
        case 'drain':
            return in_array(71, yield BackgroundTasks::drain(), strict: true)
                ? 'Задача 71 выполнена'
                : 'Нет новых результатов';
        case 'inspect':
            $tag = yield Nfc::inspect();
            return implode(', ', $tag['technologies']) . ': ' . $tag['kind'];
        case 'read':
            return (yield Nfc::read()) === 'SurfacePHP' ? 'Текст SurfacePHP подтверждён' : 'Прочитан другой текст';
        case 'write':
            yield Nfc::write('SurfacePHP');
            return 'Записано. Проверь чтение';
        case 'scan':
            $devices->value = [];
            if (!(yield Ble::authorize()) || !yield Ble::requestEnable()) {
                return 'Bluetooth недоступен';
            }
            $rows = yield Ble::scan();
            usort($rows, static fn($a, $b) => $b['rssi'] <=> $a['rssi']);
            $devices->value = $rows;
            $page->value = 'devices';
            return 'Найдено: ' . count($rows) . '. Выбери своё устройство';
        case 'disconnect':
            yield Ble::disconnect();
            return yield Ble::state();
        default:
            $device = $devices->value[(int) substr($id, offset: 4)];
            yield Ble::connect($device['address'], wait: true);
            $name = $device['name'] ?? yield Ble::connectedName();
            return 'Подключено: ' . ($name ?? 'без имени');
    }
}

$page = new Signal('phone', key: false);
$devices = new Signal([], key: false);
$photos = new Signal([], key: false);
$offset = new Signal(0, key: false);
$status = new Signal('Выбери проверку', key: false);
$busy = new Signal(false, key: false);
$run = static function (string $id) use ($status, $busy, $devices, $page, $photos, $offset): void {
    if ($busy->value) {
        return;
    }
    $offset->value = 0;
    $busy->value = true;
    $status->value = match ($id) {
        'inspect', 'read', 'write' => 'Поднеси метку в течение 30 с',
        'scan' => 'Поиск BLE: 5 с',
        default => 'Выполняется…',
    };
    $steps = checkAction($id, $devices, $page, $photos);
    $fail = static function (Throwable $error) use ($status, $busy): void {
        $busy->value = false;
        $status->value = $error instanceof NativePluginException ? $error->reason : $error->getMessage();
    };
    $next = static function ($value = null) use (&$next, $steps, $fail, $status, $busy): void {
        try {
            $request = func_num_args() === 0 ? $steps->current() : $steps->send($value);
            if ($request === null) {
                $status->value = $steps->getReturn();
                $busy->value = false;
                return;
            }
            $request->then($next, $fail);
        } catch (Throwable $error) {
            $fail($error);
        }
    };
    $next();
};

$groups = [
    'phone' => [
        'permission' => 'Доступ к камере',
        'camera' => 'Сделать фото',
        'qr' => 'QR и штрихкод',
        'bio' => 'Биометрия',
        'gps' => 'Местоположение',
        'vibrate' => 'Вибрация',
        'weak' => 'Слабая',
        'strong' => 'Сильная',
    ],
    'share' => [
        'text' => 'Отправить текст',
        'files' => 'Поделиться снимками',
        'clear' => 'Удалить снимки',
        'map' => 'Открыть карту',
        'version' => 'Проверить версию',
        'store' => 'Открыть магазин',
        'embedded' => 'Встроенная карта',
    ],
    'system' => [
        'set' => 'Добавить в меню иконки',
        'take' => 'Проверить запуск',
        'remove' => 'Убрать из меню иконки',
        'job' => 'Запланировать задачу',
        'drain' => 'Проверить выполнение',
        'pin' => 'На рабочий стол',
    ],
    'radio' => [
        'inspect' => 'Тип NFC-метки',
        'read' => 'Читать NDEF',
        'confirm' => 'Запись NDEF…',
        'scan' => 'Найти BLE',
        'disconnect' => 'Отключить BLE',
    ],
    'confirm' => ['write' => 'Заменить NDEF на SurfacePHP', 'back' => 'Отмена'],
];
App::run(static function () use ($groups, $devices, $page, $status, $busy, $run, $offset): Column {
    $nodes = [new Text('title', 'Surface Checks', fontSize: 23), new Text('status', $status->value)];
    foreach ([
        ['phone' => 'Телефон', 'share' => 'Отправка'],
        ['system' => 'Система', 'radio' => 'Радио'],
    ] as $i => $tabs) {
        $buttons = [];
        foreach ($tabs as $id => $label) {
            $buttons[] = new Button(
                'tab-' . $id,
                $label,
                static fn() => $page->value = $id,
                disabled: $busy->value,
                class: 'flex-1 h-11 rounded-md items-center justify-center '
                . ($page->value === $id ? 'bg-blue-600 text-white' : 'bg-slate-200 text-black'),
            );
        }
        $nodes[] = new Row('tabs-' . $i, $buttons, spacing: 8);
    }
    $actions = $groups[$page->value] ?? [];
    if ($page->value === 'devices') {
        foreach (array_slice($devices->value, $offset->value, length: 5, preserve_keys: true) as $index => $device) {
            $label =
                ($device['name'] ?? 'BLE')
                . ' · '
                . substr($device['address'], offset: -5)
                . ' · '
                . $device['rssi']
                . ' dBm';
            $nodes[] = new Button(
                'ble-' . $index,
                $label,
                static fn() => $run('ble-' . $index),
                disabled: $busy->value || !$device['connectable'],
            );
        }
        if (count($devices->value) > 5) {
            $nodes[] = new Button(
                'more',
                'Следующие',
                static fn() => $offset->value = ($offset->value + 5) >= count($devices->value) ? 0 : $offset->value + 5,
                disabled: $busy->value,
            );
        }
        $actions = ['disconnect' => 'Отключить BLE'];
    }
    foreach ($actions as $id => $label) {
        $nodes[] = new Button(
            $id,
            $label,
            static fn() => match ($id) {
                'confirm' => $page->value = 'confirm',
                'back' => $page->value = 'radio',
                default => $run($id),
            },
            disabled: $busy->value,
        );
    }
    return new Column('checks', $nodes, spacing: 8, padding: 16);
});
