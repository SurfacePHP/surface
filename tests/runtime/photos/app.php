<?php

declare(strict_types=1);

use Surface\App;
use Surface\Button;
use Surface\Column;
use Surface\Photos\Photos;
use Surface\Signal;
use Surface\Text;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

$dir = getenv('SURFACE_DATA_DIR');
if (!$dir || !is_file("$dir/fixture")) {
    throw new LogicException('Run with tests/linux-photos.php');
}
$unexpected = static fn() => throw new LogicException('Invalid request reached the service');
foreach ([
    static fn() => Photos::pick($unexpected, limit: 0),
    static fn() => Photos::pick($unexpected, quality: INF),
    static fn() => Photos::pick($unexpected, quality: 1.1),
    static fn() => Photos::pick($unexpected, maxDimension: -1),
    static fn() => Photos::thumbnail('item', 0, $unexpected),
    static fn() => Photos::load('item', $unexpected, quality: -0.01),
    static fn() => Photos::recent($unexpected, limit: 0),
    static fn() => Photos::picker('photos', $unexpected, -1),
] as $invalid) {
    try {
        $invalid();
        throw new LogicException('Expected a validation error');
    } catch (InvalidArgumentException) {
    }
}

$status = new Signal('Ready', key: false);
$pick = static function () use ($dir, $status): void {
    if ($status->value === 'Picking') {
        return;
    }
    $status->value = 'Picking';
    $case = file_get_contents("$dir/case");
    $then = static function ($images, $error) use ($dir, $status, $case): void {
        $result = ['case' => $case, 'error' => $error, 'images' => []];
        foreach ($images ?? [] as $index => $image) {
            $encoded = $image['base64'];
            unset($image['base64']);
            if ($encoded !== null) {
                $bytes = base64_decode($encoded, true);
                if ($bytes === false || strlen($bytes) !== $image['size']) {
                    throw new LogicException('Image length mismatch');
                }
                file_put_contents("$dir/returned-$index", $bytes);
                $image['sha256'] = hash('sha256', $bytes);
            }
            $result['images'][] = $image;
        }
        $status->value = match (true) {
            $error !== null => 'Rejected',
            $images === [] => 'Cancelled',
            ($images[0]['status'] ?? '') === 'tooLarge' => 'Withheld',
            default => 'Selected ' . count($images),
        };
        file_put_contents("$dir/results.jsonl", json_encode($result, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
    };
    Photos::pick(
        $then,
        limit: $case === 'multiple' ? 2 : 1,
        maxDimension: in_array($case, ['scale', 'multiple', 'retry'], true) ? 64 : null,
        quality: $case === 'quality' ? 0.25 : null,
    );
};
App::run(
    static fn() => new Column(
        'panel',
        [
            new Text('status', $status->value, fontSize: 22),
            new Button('choose', 'Choose', $pick),
        ],
        padding: 18,
        spacing: 12,
    ),
    'Photo selection',
    460,
    180,
);
