<?php

declare(strict_types=1);

use Surface\NshCallbacks;
use Surface\UrlLauncher\UrlLauncher;

require dirname(__DIR__, 3) . '/autoload.php';
require dirname(__DIR__, 3) . '/tests/support.php';
require dirname(__DIR__) . '/src/UrlLauncher.php';

foreach (['file:///etc/passwd', 'javascript:alert(1)', '//host', 'https://user@host', 'https://a/%zz',
    'https://example.org/' . str_repeat('a', 16384), "https://host/\n"] as $invalid) {
    try {
        UrlLauncher::web($invalid);
        throw new RuntimeException('Invalid link accepted');
    } catch (InvalidArgumentException) {
    }
}
foreach ([fn() => UrlLauncher::phone('*123#'), fn() => UrlLauncher::sms('+1?body=x'),
    fn() => UrlLauncher::email('a@example.org', "Hi\r\nBcc:x@example.org")] as $invalid) {
    try {
        $invalid();
        throw new RuntimeException('Unsafe recipient accepted');
    } catch (InvalidArgumentException) {
    }
}
ensure(NshCallbacks::calls() === [], 'Invalid link queued');
$results = [];
$then = static function ($value, $error) use (&$results) {
    $results[] = [$value, $error];
};
$ids = [
    UrlLauncher::web('https://example.org/help', $then),
    UrlLauncher::email('a+b@example.org', 'Тест', 'x&y', $then),
    UrlLauncher::phone('+15550100', $then),
    UrlLauncher::sms('5550100', $then),
];
$urls = ['https://example.org/help', 'mailto:a%2Bb@example.org?subject=' . rawurlencode('Тест') . '&body=x%26y',
    'tel:+15550100', 'sms:5550100'];
$calls = NshCallbacks::calls();
ensure(count($calls) === 4 && count(array_unique($ids)) === 4, 'Dispatch count');
foreach ($ids as $i => $id) {
    ensure($calls[$i] === ['id' => $id, 'method' => 'Linking.openURL', 'arguments' => [$urls[$i]]], 'Wrong link');
    NshCallbacks::complete($i === 1 ? compact('id') + ['ok' => false, 'error' => 'denied']
        : compact('id') + ['ok' => true, 'value' => $i !== 2]);
}
ensure($results === [[true, null], [null, 'denied'], [false, null], [true, null]], 'Lost callback');
echo "URL validation, encoding, dispatch, rejection and retry passed (simulated completions)\n";
