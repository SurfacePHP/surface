<?php

declare(strict_types=1);

// Exercise the APK probes with synthetic PackageManager replies before
// spending an emulator boot on the same version checks.
require __DIR__ . '/support.php';
require_once ROOT . '/plugins/force-update/src/ForceUpdate.php';
require_once ROOT . '/plugins/nfc/src/Nfc.php';

use Surface\Signal;

final class PackageManagerFixture
{
    public static int $installed = 2_000_102;
    public static array $observed = [];
}

function surface_native_call(string $plugin, string $operation, string $payload): string
{
    if ($plugin === 'nfc' && $operation === 'available') {
        return '{"ok":true,"value":false}';
    }
    ensure($plugin === 'force_update' && $operation === 'check', 'Unexpected call');
    $minimum = json_decode($payload, flags: JSON_THROW_ON_ERROR)->minimum;
    PackageManagerFixture::$observed[] = $minimum;
    $installed = PackageManagerFixture::$installed;
    return json_encode([
        'ok' => true,
        'value' => [
            'installed' => $installed,
            'minimum' => $minimum,
            'required' => $installed < $minimum,
        ],
    ], JSON_THROW_ON_ERROR);
}

$work = workspace('android-threshold');
directory("$work/vendor");
file_put_contents("$work/vendor/autoload.php", "<?php\n");
putenv('SURFACE_AUTOLOAD=' . realpath(ROOT . '/autoload.php'));
$fixture = "$work/vendor/surface-test-build.txt";
foreach (['checks', 'plugins'] as $name) {
    copy(__DIR__ . "/runtime/android-$name/app.php", "$work/$name.php");
    require "$work/$name.php";
}

foreach ([1, 2_000_101, 2_000_102, 2_000_200, 2_000_000_000] as $installed) {
    PackageManagerFixture::$installed = $installed;
    foreach ([$installed, $installed + 1] as $expected) {
        file_put_contents($fixture, "$expected\n");
        foreach (['checks', 'plugins'] as $probe) {
            PackageManagerFixture::$observed = [];
            $steps = $probe === 'checks'
                ? checkAction('version', new Signal([]), new Signal('phone'), new Signal([]))
                : checks();
            try {
                $steps->send($steps->current()->result());
                if ($probe === 'checks') {
                    ensure(
                        !$steps->valid()
                        && str_contains($steps->getReturn(), "обновление: $installed < " . ($installed + 1)),
                        'The update prompt does not describe this APK',
                    );
                    ensure(PackageManagerFixture::$observed === [$installed + 1], 'Wrong minimum build');
                } else {
                    $steps->send($steps->current()->result());
                    $steps->send($steps->current()->result());
                    ensure(
                        PackageManagerFixture::$observed === [1, $installed, $installed + 1],
                        'Missing version boundaries',
                    );
                }
            } catch (RuntimeException $error) {
                ensure(
                    $expected !== $installed
                    && in_array(
                        $error->getMessage(),
                        [
                            'Unexpected installed version',
                            'Неверное сравнение версий',
                        ],
                        true,
                    ),
                    $error->getMessage(),
                );
                continue;
            }
            ensure($expected === $installed, "Probe accepted a mismatched APK: $probe");
        }
    }
}
echo "Two probes, five version codes and ten mismatches verified\n";
