<?php

declare(strict_types=1);

use Surface\ImageCropper\ImageCropper;

require dirname(__DIR__, 2) . '/native-test.php';
require dirname(__DIR__) . '/src/ImageCropper.php';

$source = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAIAAAB7QOjdAAAAD0lEQVR4nGP4z8DA8J8BAAf/Af8Bf4mnAAAAAElFTkSuQmCC';
$target = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNg+M8AAAICAQB7CYF4AAAAAElFTkSuQmCC';
$bytes = base64_decode($source, true);
$args = ['image' => $source, 'x' => 1, 'y' => 0, 'width' => 1, 'height' => 1];
$crop = fn() => ImageCropper::crop($bytes, 1, 0, 1, 1);
probe('image_cropper', 'crop', $args, $crop, null, 'busy');
probe('image_cropper', 'crop', $args, $crop, $target);
invalidInput(fn() => ImageCropper::crop('data', 0, 0, 1, 1));
foreach ([[-1, 0, 1, 1], [0, 0, 0, 1], [0, 0, 2048, 2048], [8191, 0, PHP_INT_MAX, 1]] as $rect) {
    invalidInput(fn() => ImageCropper::crop($bytes, ...$rect));
}
echo "Image cropper: validated bounds, simulated PNG transfer and retry passed\n";
