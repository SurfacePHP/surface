<?php

declare(strict_types=1);

function sampleFrame(string $file, string $expected, string $tmp): void
{
    ensure(getimagesize($file)[2] === IMAGETYPE_PNG, 'Expected screenshot');
    foreach ([['-resize', '300%', '-negate'], ['-colorspace', 'gray', '-threshold', '65%', '-negate', '-resize', '200%']] as $i => $args) {
        run(['magick', $file, ...$args, $tmp]);
        $actual = output(['tesseract', $tmp, 'stdout', '--psm', $i === 0 ? '6' : '11', 'quiet']);
        if (str_contains(preg_replace('/\s+/', '', $actual), str_replace(' ', '', $expected))) {
            return;
        }
    }
    throw new RuntimeException("Cannot confirm $expected on $file: $actual");
}

function checkSamples(string $root): array
{
    putenv('OMP_THREAD_LIMIT=1');
    putenv('MAGICK_THREAD_LIMIT=1');
    $id = 52618352148;
    $sha = '2f60301e735b49b78c802df485f01d62a79b45c8';
    $run = rcGet("runs/$id");
    rcRepository($run);
    $job = rcGet('jobs/162826161283');
    ensure($run->id === $id && $run->workflow_id === 473544598 && $run->head_branch === 'ci/verify-rc6'
        && $run->head_sha === $sha && $run->event === 'push' && $run->conclusion === 'success'
        && $job->name === 'performance' && $job->run_id === $id && $job->head_sha === $sha && $job->id === 162826161283
        && $job->runner_group_id === 0 && $job->labels === ['ubuntu-24.04'] && $job->run_attempt === 1
        && $job->conclusion === 'success' && array_all($job->steps, fn($step) => $step->conclusion === 'success'),
        'Wrong measurement job');
    $item = rcOne(rcList(rcGet("runs/$id/artifacts?per_page=100"), 'artifacts'), "linux-benchmark-$sha");
    ensure(!$item->expired && $item->id === 18187914081 && $item->size_in_bytes === 546177
        && $item->workflow_run->id === $id && $item->workflow_run->head_sha === $sha
        && $item->digest === 'sha256:2784d5e8f7a789533d6010bb3f5e31ab2dd4a2dd404959e33ef3f74c3868bb56',
        'Changed measurements');
    $proof = (object) ['run' => $id, 'job' => rcFields($job, ['id', 'run_attempt', 'runner_id']),
        'artifact' => rcFields($item, ['id', 'name', 'digest', 'size_in_bytes'])];
    $proof->logSha256 = rcVerifyUpload($proof, rcApi("jobs/$job->id/logs"));
    $dir = downloadVerified($proof, "$root/measure");
    $summary = readJson("$dir/summary.json");
    $samples = $sustained = $runtimes = [];
    $frames = 0;
    foreach (['1-5', '2-6', '3-6', '4-5'] as $block) {
        $version = (int) substr($block, -1);
        $source = $version === 5 ? BASELINE : COMMIT;
        $sha256 = $version === 5 ? 'e2975ea4be6af34296dafcef69010125f11a86cb4a4572793fb177f372002145'
            : '6cc7157fc9580967c1b43db58eb6242f40d298a37676f90cc7fad721e32c3dc4';
        $bench = readJson("$dir/bench$version.json");
        $receipt = readJson("$dir/receipt$version.json");
        $row = readJson("$dir/$block.json");
        $host ??= $row->host;
        $runtimes[$version] ??= $row->runtime;
        ensure(hash_file('sha256', "$dir/bench$version.json") === $sha256 && $bench->source->sha === $source
            && $receipt->sha === $source && $receipt->artifact->id === ($version === 5 ? 18180583563 : 18185907577)
            && $receipt->files->{'release/surface-sdk-linux-x64.zip'} === $row->sdk && $row->sdk === $bench->result->sdk
            && $row->block === $block && $row->host === $host && $row->fixture === $summary->fixture
            && rcHash($row->runtime) && $row->runtime === $runtimes[$version] && $row->hz > 0, 'Different measurement inputs');
        foreach (['startupMs', 'reloadMs', 'rssKiB', 'pssKiB', 'idleCpuPercent'] as $field) {
            $values = $row->$field;
            ensure(count($values) === ($field === 'reloadMs' ? 10 : 6) && array_is_list($values)
                && array_all($values, fn($v) => is_numeric($v) && is_finite($v) && ($field === 'idleCpuPercent' ? $v >= 0 : $v > 0)),
                "Invalid $field");
            $samples[$version][$field] = [...($samples[$version][$field] ?? []), ...$values];
        }
        ensure(count($row->idle) === 6, "Missing launches: $block");
        $shots = ['watch-initial' => 'Revision Alpha', 'watch-click' => 'Changed'];
        foreach (['Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot', 'Golf', 'Hotel', 'India', 'Juliet', 'Kilo'] as $word) {
            $shots["watch-$word"] = "Revision $word Changed";
        }
        foreach ($row->idle as $index => $points) {
            ensure(count($points) === ($index === 5 ? 60 : 1), 'Missing idle sample');
            $first = $previous = $points[0];
            foreach ($points as $n => $point) {
                ensure($point->start === $first->start && $point->ticks >= $previous->ticks && $point->Pss > 0
                    && $point->Rss >= $point->Pss && (!$n || $point->ns - $previous->ns >= 4.99e9), 'Invalid process samples');
                $previous = $point;
            }
            $shots["launch-$index"] = 'Ready';
            $shots["clicked-$index"] = 'Changed';
            $shots["awake-$index"] = 'Complete';
        }
        $sustained[$block] = ['seconds' => ($previous->ns - $first->ns) / 1e9,
            'cpuTicks' => $previous->ticks - $first->ticks, 'cpuPercent' => $row->idleCpuPercent[5],
            'rssChangeKiB' => $previous->Rss - $row->rssKiB[5], 'pssChangeKiB' => $previous->Pss - $row->pssKiB[5]];
        echo "Long idle $block ", json_encode($sustained[$block]), "\n";
        foreach ($shots as $key => $text) {
            sampleFrame("$dir/$block/$key.png", $text, "$root/reading.png");
            ++$frames;
        }
    }
    foreach ($samples as $version => $columns) {
        foreach ($columns as $field => $values) {
            sort($values, SORT_NUMERIC);
            $n = count($values);
            $half = intdiv($n, 2);
            $median = ($values[$half - 1] + $values[$half]) / 2;
            $reported = $summary->results->$field;
            ensure($n === $reported->nPerVersion && $median == ($version === 5 ? $reported->before : $reported->after)
                && $reported->delta == $reported->after - $reported->before, 'Incorrect summary');
            $stats[$version][$field] = compact('n', 'median') + ['min' => $values[0], 'max' => end($values),
                'p95' => $values[(int) ceil(0.95 * $n) - 1]];
            echo "RC.$version $field ", json_encode($stats[$version][$field]), "\n";
        }
    }
    ensure($frames === 120, 'Missing screenshot');
    echo "$frames verified frames across four measurement blocks\n";
    return compact('proof', 'frames', 'stats', 'sustained', 'runtimes');
}
