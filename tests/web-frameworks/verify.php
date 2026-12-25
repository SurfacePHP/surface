<?php
declare(strict_types=1);
require __DIR__.'/server.php';
foreach (['laravel' => 'Laravel Blade fixture', 'symfony' => 'Symfony Twig fixture'] as $framework => $heading) {
    $project = (getenv('SURFACE_WEB_FIXTURES') ?: ROOT.'/.surface/web-framework-fixtures')."/$framework";
    $address = freeAddress();
    $log = fopen("$project/server.log", 'w');
    $server = proc_open([getenv('PHP_BIN') ?: ROOT.'/.surface/runtime/bin/php', '-S', $address, '-t', 'public', 'public/index.php'],
        [STDIN, $log, $log], $pipes, $project);
    try {
        waitServer($server, $address);
        $client = curl_init();
        curl_setopt($client, CURLOPT_COOKIEFILE, '');
        $request = function (string $path, ?array $form = null, int $status = 200) use ($address, &$client) {
            curl_setopt_array($client, [CURLOPT_URL => "http://$address$path", CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 15, CURLOPT_RETURNTRANSFER => true]);
            if ($form === null) {
                curl_setopt($client, CURLOPT_HTTPGET, true);
            } else {
                curl_setopt($client, CURLOPT_POSTFIELDS, http_build_query($form));
            }
            $body = curl_exec($client);
            ensure($body !== false && curl_getinfo($client, CURLINFO_RESPONSE_CODE) === $status, "Unexpected response: $path ".substr((string) $body, 0, 500));
            ensure($status !== 200 || str_starts_with(curl_getinfo($client, CURLINFO_CONTENT_TYPE), 'text/html'), 'Expected HTML');
            return $body;
        };
        $page = $request('/');
        ensure(str_contains($page, $heading) && str_contains($page, 'Count: 0') && preg_match('/name="_token"\s+value="([^"]+)"/', $page, $match), 'Missing CSRF token or heading');
        $fields = ['_token' => $match[1]];
        $request('/increment', ['_token' => 'invalid'], $framework === 'laravel' ? 419 : 403);
        $request('/login', $fields + ['pin' => 'wrong'], 403);
        $request('/export', null, 403);
        $request('/report', null, 403);
        ensure(str_contains($request('/increment', $fields), 'Count: 1') && curl_getinfo($client, CURLINFO_EFFECTIVE_URL) === "http://$address/", 'POST redirect failed');
        ensure(curl_getinfo($client, CURLINFO_COOKIELIST) && str_contains($request('/'), 'Count: 1'), 'Session missing');
        $client = curl_init();
        ensure(str_contains($request('/'), 'Count: 0'), 'Session leaked');
        echo "$framework: GET, POST, cookie persistence and isolation passed\n";
    } finally {
        stopTest($server);
        fclose($log);
    }
}
