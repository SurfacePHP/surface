<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';

const SAMPLE_FIELDS = [
    'windowMappedMs',
    'idleCpuPct',
    'rssKiB',
    'pssKiB',
    'privateKiB',
    'anonymousKiB',
    'threads',
    'editToPhpMs',
];

const SIZE_FIELDS = ['bundleBytes', 'webBundleBytes', 'sdkRuntimeBytes'];

const MATCH_FIELDS = [
    'host',
    'display',
    'limits',
    'env',
    'script',
    'displayScript',
    'template',
    'clockHz',
    'idleSeconds',
];

function linuxMetrics(string $file): object
{
    $raw = file_get_contents($file);
    $data = json_decode($raw, flags: JSON_THROW_ON_ERROR);
    $count = count($data->samples);
    ensure(
        $count >= 3 && count($data->editToPhpMs) === $count,
        "$file: at least three launches and as many reloads required",
    );
    foreach (SAMPLE_FIELDS as $field) {
        $values = $field === 'editToPhpMs' ? $data->$field : array_column($data->samples, $field);
        ensure(
            count($values) === $count
            && array_all($values, fn($v) => (is_int($v) || is_float($v)) && is_finite($v) && $v >= 0),
            "$file: invalid sample: $field",
        );
        sort($values, SORT_NUMERIC);
        $median = ($values[intdiv($count, 2)] + $values[intdiv($count - 1, 2)]) / 2;
        $reported = $data->median->$field;
        ensure(
            (is_int($reported) || is_float($reported)) && $median == $reported,
            "$file: inconsistent median: $field",
        );
    }
    foreach (SIZE_FIELDS as $field) {
        ensure(is_int($data->$field) && $data->$field > 0, "$file: invalid size: $field");
    }
    $runtime = (array) $data->runtimeBytes;
    ensure(
        array_all($runtime, fn($bytes) => is_int($bytes) && $bytes >= 0)
        && array_sum($runtime) === $data->sdkRuntimeBytes,
        "$file: invalid runtime size total",
    );
    $data->sha256 = hash('sha256', $raw);
    return $data;
}

function compareLinuxMetrics(object $before, object $after): array
{
    foreach (MATCH_FIELDS as $field) {
        $a = $before->$field;
        $b = $after->$field;
        ensure(is_object($a) && is_object($b) ? $a == $b : $a === $b, "Different benchmark conditions: $field");
        $conditions[$field] = $a;
    }
    $samples = count($before->samples);
    ensure($samples === count($after->samples), 'Different numbers of launches');
    foreach ([$before, $after] as $source) {
        $input = [];
        foreach ([
            'version',
            'sha256',
            'sdk',
            'standalone',
            'watcher',
            'watchHelper',
            'webIncludesEmbed',
            'runtimeBytes',
        ] as $key) {
            $input[$key] = $source->$key;
        }
        $inputs[] = $input;
    }
    foreach ([...SAMPLE_FIELDS, ...SIZE_FIELDS] as $field) {
        $sample = in_array($field, SAMPLE_FIELDS, true);
        $a = $sample ? $before->median->$field : $before->$field;
        $b = $sample ? $after->median->$field : $after->$field;
        $metrics[$field] = ['before' => $a, 'after' => $b, 'change' => $b - $a];
        if ($field !== 'idleCpuPct' && $a != 0) {
            $metrics[$field]['changePercent'] = round((100 * ($b - $a)) / $a, 2, PHP_ROUND_HALF_EVEN);
        }
    }
    return compact('conditions', 'samples', 'inputs', 'metrics');
}

if (realpath($argv[0]) === __FILE__) {
    [$before, $after] = array_splice($argv, 1, 2);
    $args = options(['report']);
    ensure(!isset($args[0]), 'Unexpected argument');
    $result = compareLinuxMetrics(linuxMetrics($before), linuxMetrics($after));
    if (isset($args['report'])) {
        testReport($args['report'], $result);
    }
    foreach ($result['metrics'] as $field => $delta) {
        $percent = isset($delta['changePercent']) ? sprintf(' (%+.2f%%)', $delta['changePercent']) : '';
        printf("%s: %.3f -> %.3f%s\n", $field, $delta['before'], $delta['after'], $percent);
    }
}
