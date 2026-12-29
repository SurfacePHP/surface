<?php

declare(strict_types=1);

use Surface\InAppReview\InAppReview as Review;

require dirname(__DIR__, 2) . '/native-test.php';
require dirname(__DIR__) . '/src/InAppReview.php';

probe('in_app_review', 'backend', [], Review::backend(...), 'storekit');
probe('in_app_review', 'request', [], Review::request(...), null, 'unavailable');
probe('in_app_review', 'request', [], Review::request(...), 'requested');
probe('in_app_review', 'store', [], Review::openStore(...), true);
probe('in_app_review', 'store', ['appleId' => '123456'], fn() => Review::openStore('123456'), true);
foreach (['0', '01', "12\n", '４２', '123?x', str_repeat('9', 19)] as $invalid) {
    invalidInput(fn() => Review::openStore($invalid));
}
echo "Review: simulated backend, prompt request, retry and store ID checks passed\n";
