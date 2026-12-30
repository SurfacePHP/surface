<?php

declare(strict_types=1);

use Surface\App;
use Surface\AppInfo\AppInfo;
use Surface\AudioRecorder\AudioRecorder;
use Surface\Battery\Battery;
use Surface\Cache\Cache;
use Surface\Csv\Csv;
use Surface\Geo\Geo;
use Surface\Geocoding\Geocoding;
use Surface\ImageCropper\ImageCropper;
use Surface\InAppReview\InAppReview;
use Surface\NativePluginException;
use Surface\PathProvider\Paths;
use Surface\Pdf\Pdf;
use Surface\Preferences\Preferences;
use Surface\Printing\Printing;
use Surface\QrGenerator\QrGenerator;
use Surface\Sensors\Sensors;
use Surface\Text;
use Surface\Timezone\Timezone;
use Surface\UrlLauncher\UrlLauncher;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/exercise.php';
require __DIR__ . '/extensions.php';

App::run(new Text('status', 'Checking mobile packages'), 'SurfacePHP mobile probes');
$data = getenv('SURFACE_DATA_DIR');
if (!$data || !is_dir($data)) {
    throw new RuntimeException('Expected an application data directory');
}
$pass = is_file("$data/probe-1.json") ? 2 : 1;
$save = static function (array $result) use ($data, $pass): void {
    $path = "$data/probe-$pass.json";
    file_put_contents("$path.tmp", json_encode(['pass' => $pass] + $result, JSON_THROW_ON_ERROR));
    rename("$path.tmp", $path);
};
try {
    $id = 'dev.surfacephp.probes';
    $prefs = new Preferences($id);
    $cache = new Cache($id, 192, static fn() => 100 + $pass);
    $value = ['Москва', '東京'];
    $bytes = "A\0B\xff";
    if ($pass === 1) {
        if ($prefs->has('cities') || $cache->has('bytes')) {
            throw new RuntimeException('Expected a clean install');
        }
        $prefs->set('cities', $value);
        $cache->set('old', 'evict me');
        $cache->set('bytes', $bytes);
        $cache->set('short', 'one second', 1);
    }
    if ($prefs->get('cities') !== $value || $cache->has('old') || $cache->get('bytes') !== $bytes
        || $cache->has('short') !== ($pass === 1)) {
        throw new RuntimeException('Storage or expiration mismatch');
    }
    if ($pass === 2 && (!$prefs->remove('cities') || !$cache->remove('bytes')
        || $prefs->has('cities') || $cache->has('bytes'))) {
        throw new RuntimeException('Removal failed');
    }
    if ($pass === 2) {
        $cache->set('cleanup', 'temporary');
        if (!$cache->clear() || $cache->has('cleanup') || $cache->clear()) {
            throw new RuntimeException('Cache cleanup failed');
        }
    }
    $invalidInputs = [];
    foreach ([
        'web' => static fn() => UrlLauncher::web('file:///not-a-web-link'),
        'email' => static fn() => UrlLauncher::email('demo@example.org', "two\nlines"),
        'phone' => static fn() => UrlLauncher::phone('not a number'),
        'sms' => static fn() => UrlLauncher::sms(''),
        'print' => static fn() => Printing::pdf('bad header'),
        'search' => static fn() => Geocoding::search(" \t"),
        'reverse' => static fn() => Geocoding::reverse(91, 20),
        'timeout' => static fn() => Sensors::read('gyroscope', 99),
    ] as $key => $call) {
        try {
            $call();
            throw new RuntimeException("Invalid input accepted: $key");
        } catch (InvalidArgumentException) {
            $invalidInputs[] = $key;
        }
    }
    $csv = new Csv();
    $rows = [$value, ['a,b', "a\nb"]];
    $export = $csv->encode($rows);
    $points = [[38.5, -120.2], [40.7, -120.95], [43.252, -126.453]];
    $route = Geo::encode($points);
    if (iterator_to_array($csv->rows($export)) !== $rows || Geo::decode($route) !== $points) {
        throw new RuntimeException('CSV or polyline round trip failed');
    }
    $pdf = Pdf::text("Report\fPage 2");
    $text = 'Проверка QR — 東京';
    $svg = QrGenerator::svg($text, 'Q');
    $matrix = QrGenerator::matrix($text, 'Q');
    $side = count($matrix);
    $raster = array_fill(0, $side, array_fill(0, $side, false));
    preg_match_all('/M(\d+) (\d+)h(\d+)v1h-\3z/', $svg, $runs, PREG_SET_ORDER);
    foreach ($runs as [, $x, $y, $length]) {
        for ($i = 0; $i < $length; ++$i) {
            $raster[$y - 4][$x - 4 + $i] = true;
        }
    }
    if ($matrix !== $raster) {
        throw new RuntimeException('QR matrix and SVG differ');
    }
    $result = exerciseExtensions($data, $pass) + [
        'portable' => exercisePortable(__DIR__),
        'invalidInputs' => $invalidInputs,
        'cacheCleared' => $pass === 2,
        'csv' => hash('sha256', $export),
        'pdf' => hash('sha256', $pdf),
        'route' => $route,
        'distanceMeters' => (int) round(Geo::distance([0, 179], [0, -179])),
        'west' => Geo::bearing([0, 0], [0, -1]),
        'localTime' => Timezone::at('Asia/Kathmandu', 1704067200)->format('Y-m-d H:i P'),
        'overlap' => Timezone::instants('America/New_York', '2024-11-03 01:30:00'),
        'storage' => $pass === 1 ? 'written' : 'restored and removed',
        'qr' => hash('sha256', $svg),
        'grid' => $side,
    ];
    $pending = array_fill_keys(['info', 'directory', 'battery', 'zone', 'paths', 'audio', 'pauseError',
        'display', 'label', 'startError', 'resumeError', 'stopError', 'cancelAudio', 'cancelSensors',
        'geocoder', 'cancelGeo', 'crop', 'review', 'printing', 'sensors', 'sample'], true);
    $complete = static function (string $key, mixed $value, ?string $error = null) use (
        &$pending, &$result, $save, $pass,
    ): void {
        if (!isset($pending[$key])) {
            $save(['error' => "Duplicate callback: $key"]);
            return;
        }
        unset($pending[$key]);
        $result[$key] = $value;
        if ($error !== null) {
            $result['error'] = "$key: $error";
        }
        if ($pending) {
            return;
        }
        if ($pass === 1 || isset($result['error'])) {
            $save($result);
            return;
        }
        // Only ask the disposable simulator to open a loopback URL.
        UrlLauncher::web('http://127.0.0.1:18765/surface-probe', static function ($opened, $error) use ($save, $result) {
            $save($result + ['opened' => $opened, 'urlError' => $error]);
        });
    };
    AppInfo::current(static function (?AppInfo $info, ?string $error) use ($complete): void {
        $complete('info', $info, $error);
        $complete('display', $info?->displayName());
        $complete('label', $info?->versionLabel());
    });
    AppInfo::dataDirectory(static fn(?string $path, ?string $error) => $complete('directory', $path, $error));
    // Never show a store, print, microphone or permission prompt in CI.
    foreach ([
        'cancelAudio' => AudioRecorder::cancel(),
        'geocoder' => Geocoding::available(),
        'cancelGeo' => Geocoding::cancel(),
        'review' => InAppReview::backend(),
        'printing' => Printing::available(),
    ] as $key => $request) {
        $request->then(static fn($value) => $complete($key, $value),
            static fn(Throwable $error) => $complete($key, null, $error->getMessage()));
    }
    $idle = static function (string $op, Closure $call) use ($complete): void {
        $failed = static fn(Throwable $e) => $complete($op . 'Error', $e instanceof NativePluginException
            && $e->plugin === 'audio_recorder' && $e->operation === $op ? $e->reason : null);
        try {
            $call()->then(static fn() => $complete($op . 'Error', null, "Unexpected audio success: $op"), $failed);
        } catch (NativePluginException $error) {
            $failed($error);
        }
    };
    AudioRecorder::status()->then(static function ($status) use ($complete, $idle): void {
        $complete('audio', $status);
        if (($status['granted'] ?? null) !== false || ($status['state'] ?? null) !== 'idle') {
            $complete('startError', null, 'Expected a fresh profile without microphone permission');
            return;
        }
        $idle('start', AudioRecorder::start(...));
    }, static function (Throwable $e) use ($complete): void {
        $complete('audio', null, $e->getMessage());
        $complete('startError', null);
    });
    foreach (['pause' => AudioRecorder::pause(...), 'resume' => AudioRecorder::resume(...),
        'stop' => AudioRecorder::stop(...)] as $op => $call) {
        $idle($op, $call);
    }
    $pixels = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAIAAAB7QOjdAAAAD0lEQVR4nGP4z8DA8J8BAAf/Af8Bf4mnAAAAAElFTkSuQmCC', true);
    ImageCropper::crop($pixels, 1, 0, 1, 1)->then(
        static fn($png) => $complete('crop', $png),
        static fn(Throwable $error) => $complete('crop', null, $error->getMessage()),
    );
    $sensorResult = static function ($value, ?string $error = null) use ($complete): void {
        $complete('sample', $value, $error);
        Sensors::cancel()->then(static fn($active) => $complete('cancelSensors', $active),
            static fn(Throwable $e) => $complete('cancelSensors', null, $e->getMessage()));
    };
    Sensors::available()->then(static function (array $available) use ($complete, $pass, $sensorResult): void {
        $complete('sensors', $available);
        $kind = $pass === 1 ? 'accelerometer' : 'gyroscope';
        $failed = static function (Throwable $error) use ($available, $kind, $sensorResult): void {
            if (!$available[$kind] && $error instanceof NativePluginException && $error->plugin === 'sensors'
                && $error->operation === 'read' && $error->reason === 'unavailable') {
                $sensorResult('unavailable');
            } else {
                $sensorResult(null, $error->getMessage());
            }
        };
        try {
            Sensors::read($kind, 5000)->then($sensorResult, $failed);
        } catch (NativePluginException $error) {
            $failed($error);
        }
    }, static function (Throwable $error) use ($complete): void {
        $complete('sensors', null, $error->getMessage());
        $complete('sample', null);
        $complete('cancelSensors', null);
    });
    Timezone::device(1704067200)->then(
        static fn($zone) => $complete('zone', $zone),
        static fn(Throwable $e) => $complete('zone', null, $e->getMessage()),
    );
    Paths::mobile()->then(static function ($paths) use ($complete, $data, $pdf, $export): void {
        try {
            if (realpath($paths['data']) !== realpath($data) || count(array_unique(array_map('realpath', $paths))) !== 3) {
                throw new RuntimeException('Unexpected application roots');
            }
            foreach (['cache' => $export, 'temporary' => $pdf] as $root => $bytes) {
                $dir = Paths::scratch($paths[$root]);
                $path = "$dir/probe";
                try {
                    if (file_put_contents($path, $bytes) !== strlen($bytes) || file_get_contents($path) !== $bytes) {
                        throw new RuntimeException("Cannot write and read $root");
                    }
                } finally {
                    if (is_file($path)) {
                        unlink($path);
                    }
                    if (!rmdir($dir)) {
                        throw new RuntimeException('Scratch cleanup failed');
                    }
                }
            }
        } catch (Throwable $error) {
            $complete('paths', null, $error->getMessage());
            return;
        }
        $complete('paths', 'verified data, cache and temporary');
    }, static fn(Throwable $e) => $complete('paths', null, $e->getMessage()));
    $failed = static function (Throwable $error) use ($complete): void {
        if ($error instanceof NativePluginException && $error->plugin === 'battery' && $error->operation === 'status'
            && $error->reason === 'System battery unavailable') {
            $complete('battery', 'unavailable');
        } else {
            $complete('battery', null, $error->getMessage());
        }
    };
    try {
        Battery::status()->then(static fn($value) => $complete('battery', $value), $failed);
    } catch (NativePluginException $error) {
        $failed($error);
    }
} catch (Throwable $error) {
    $save(['error' => $error->getMessage()]);
}
