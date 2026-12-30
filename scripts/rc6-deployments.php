<?php

declare(strict_types=1);

// Recheck the deployment jobs independently of the kit builders. These
// archives contain reports, not application binaries. Never execute their contents.
function deploymentRecords(string $root, string $target, string $kind, array $pin): array
{
    [$id, $jobId, $artifactId, $hash, $sha, $tree] = $pin;
    $branch = 'ci/verify-rc6';
    $windows = $target === 'windows-x64';
    $runner = $target === 'linux-x64' ? 'ubuntu-24.04' : ($windows ? 'windows-2022' : 'macos-15');
    $checks = match ($kind) {
        'packages' => ['Check both source trees and the original SDK', 'Test packaged apps independently',
            'Install GNOME runtime in an isolated user directory and test the Flatpak sandbox',
            'Check all five deliveries against the same installed runtime'],
        'installer' => ['Verify original producer, both ZIPs and every file before installing',
            $windows ? 'Exercise Windows package deployment on the disposable runner'
                : 'Exercise macOS Installer on the disposable runner'],
        'clean' => ['Verify the archive producer and extract both ZIP layers into a fresh workspace',
            $windows ? 'Verify the extracted Windows kit and run the documented portable checks'
                : 'Build from the extracted macOS kit and exercise its Apple probes'],
    };
    $label = $kind === 'packages' ? 'packages' : "$kind ($target)";
    [$run, $job, $items] = originalJob((object) compact('sha', 'tree', 'branch'), $id, $label, $runner, $checks);
    $name = match ($kind) {
        'packages' => 'signed-formats',
        'installer' => "deployment-$target",
        'clean' => "clean-$target",
    } . "-$job->run_attempt";
    $artifact = rcOne($items, $name);
    $origin = $artifact->workflow_run;
    ensure($job->id === $jobId && $artifact->id === $artifactId && $artifact->digest === "sha256:$hash"
        && !$artifact->expired && $artifact->size_in_bytes > 0 && $artifact->size_in_bytes < 131072
        && $origin->id === $id && $origin->head_sha === $sha && $origin->head_branch === $branch
        && $origin->repository_id === RC_REPO_ID && $origin->head_repository_id === RC_REPO_ID, 'Unexpected deployment');
    $proof = (object) ['run' => $id, 'workflow' => $run->workflow_id, 'sha' => $sha, 'tree' => $tree,
        'job' => rcFields($job, ['id', 'name', 'runner_id', 'labels', 'run_attempt', 'started_at', 'completed_at']),
        'artifact' => rcFields($artifact, ['id', 'name', 'digest', 'size_in_bytes', 'created_at'])];
    $log = rcApi("jobs/$jobId/logs");
    $proof->job->logSha256 = rcVerifyUpload($proof, $log);
    $dir = downloadVerified($proof, "$root/$name");
    if ($kind !== 'packages') {
        hostKit($target, readJson("$dir/input.json"));
    }
    return [$dir, str_replace("\r\n", "\n", $log), $proof];
}

function deploymentLine(string $log, string $text): void
{
    ensure(substr_count($log, "Z $text\n") === 1, "Expected exactly one observation: $text");
}

function verifyDeployment(object $report, string $format, string $log): void
{
    $windows = $format === 'msix';
    ensure($report->format === $format && $report->cleanup === true && count($report->builds) === 2
        && array_column($report->builds, 'version') === ['1.2.3', '1.2.4']
        && count(array_unique(array_column($report->builds, 'sha256'))) === 2, 'Missing upgrade or cleanup');
    if ($windows) {
        ensure(preg_match('/^dev\.probe\.[0-9a-f]{32}$/D', $report->id)
            && $report->signing === 'temporary' && $report->downgrade === 'rejected', 'Wrong MSIX identity or rollback');
        preg_match_all('/Z Activated ' . preg_quote($report->id, '/') . '_([a-z0-9]+)!App PID ([1-9]\d*)$/m', $log, $matches);
        ensure(count($matches[0]) === 2 && count(array_unique($matches[1])) === 1, 'Wrong MSIX activation');
        deploymentLine($log, 'PASS MSIX: install, upgrade, runtime, downgrade rejection and removal');
    } else {
        ensure(preg_match('/^dev\.surfacephp\.probe\.[0-9a-f-]{36}$/D', $report->id)
            && $report->signing === 'ad hoc app, unsigned installer', 'Wrong PKG identity or signing');
        deploymentLine($log, 'PASS macOS Installer: install, upgrade, runtime and cleanup');
    }
    foreach ($report->builds as $build) {
        ensure($build->count === 2 && rcHash(strtolower($build->sha256)), 'Missing installed runtime');
        if ($windows) {
            ensure($build->installed === "{$report->id}_{$build->version}.0_x64__{$matches[1][0]}", 'Wrong registered package');
            deploymentLine($log, "PASS installed MSIX $build->version.0, Count: 2, SHA-256 $build->sha256");
        } else {
            ensure($build->receipt === true, 'Missing PKG receipt');
            deploymentLine($log, "PASS installed PKG $build->version.42: Count: 2, SHA-256 $build->sha256");
        }
    }
}

function deploymentProofs(string $root, object $source): array
{
    $checks = [];
    foreach ([
        'windows-x64' => [52627054109, 162855725461, 18189004085, 'afb9b047f4df0bbb35d1bffe3a9d729f5f89ef8d451cef9f02b7d9d792b93c1d',
            '30a256ef50a1bcdfb93fac76cf0694f9c68b0aa1', '774e32d595615ad2eda6b0830a4400e567b4c0ed'],
        'macos-arm64' => [52627974899, 162885136867, 18194479112, 'c5f8c392444a1067653f8820f2c56e8274b2aa0e0ee6d0f994e2bf8119f7ad3f',
            '314c95d4ce24134bba54229cfa960515fc1b56a3', '8352742e418577c389937729a03ed86b406343be'],
    ] as $target => $pin) {
        [$dir, $log, $proof] = deploymentRecords($root, $target, 'clean', $pin);
        if ($target === 'windows-x64') {
            $runtime = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents("$dir/portable/runtime.json")),
                flags: JSON_THROW_ON_ERROR);
            ensure(count((array) $proof->files) === 2 && $runtime->status === 'PASS' && $runtime->level === 'runtime'
                && strtolower($runtime->sdk) === '56fbadb7914494bfd71836331946334fc19e0a45798c060ec4b29eac1f63aae5'
                && array_column($runtime->cases, 'case') === ['counter', 'extensions', 'device', 'create', 'isolated',
                    'restart-and-remove', 'absent'] && count($runtime->cases) === 7
                && array_all($runtime->cases, fn($r) => $r->status === 'PASS' && rcHash(strtolower($r->log))),
                'Incomplete Windows runtime');
            deploymentLine($log, 'PASS ShortcutInput: Unassigned');
            deploymentLine($log, 'PASS Windows clean kit, seven portable launches');
        } else {
            $analysis = readJson("$dir/apple/sources.json");
            $mac = readJson("$dir/apple/mac.json");
            $sim = readJson("$dir/apple/simulator.json");
            ensure(count((array) $proof->files) === 4 && $analysis->level === 'analysis'
                && $analysis->source->packages == $mac->source->packages
                && $mac->level === 'runtime/ABI' && count((array) $mac->cases) === 11
                && array_all((array) $mac->cases, fn($r) => $r->status === 'PASS' && str_starts_with($r->observations->abi, 'PASS '))
                && $sim->level === 'emulator' && count((array) $sim->source->packages) === 10
                && $sim->created !== null && $sim->deleted === $sim->created
                && $sim->stages == (object) array_fill_keys(['grant', 'revoke', 'grant-again'], 'PASS')
                && array_all([$analysis, $mac, $sim], fn($r) => $r->status === 'PASS' && $r->source->sha256 === GENERATION),
                'Incomplete Apple observations');
            deploymentLine($log, 'PASS macOS clean kit, 85 packages, two standalone exports, macOS and iOS probes');
        }
        $checks[$target] = $proof;
        echo "Verified clean $target\n";
    }
    $rejected = 0;
    foreach ([
        'windows-x64' => [52635396256, 162883780267, 18194200666, '388a7fd243f4551cf07978e996466301a028cc29630a23c2f6b4986a6cf59b91',
            'd7eac59f5fc2e9f1de50f82b4e9b85efcc94b5b1', '25ff3ca3c370da5d7a034a117d05d0c5db75c2d3'],
        'macos-arm64' => [52631717098, 162871475734, 18193200953, 'c18bdc6519c2b0d9f4ae8aab955283c4886500c18dd4c14c73e75c9c2ad1afe5',
            'f9fb94f5f14bf2f8f4cdcb02bb7e9fc17858a8ab', 'e1bf72aa37a30b4f7f60b7399f1062008d5b9028'],
    ] as $target => $pin) {
        [$dir, $log, $proof] = deploymentRecords($root, $target, 'installer', $pin);
        $format = $target === 'windows-x64' ? 'msix' : 'pkg';
        ensure(count((array) $proof->files) === 2, 'Unexpected deployment payload');
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents("$dir/deployment.json"));
        $report = json_decode($raw, flags: JSON_THROW_ON_ERROR);
        verifyDeployment($report, $format, $log);
        foreach ([
            fn($r) => $r->cleanup = false,
            fn($r) => $r->builds[1] = $r->builds[0],
            fn($r) => $r->builds[0]->count = 1,
            fn($r) => $r->builds[1]->sha256 = str_repeat('0', 64),
            fn($r) => $format === 'msix' ? $r->downgrade = 'accepted' : $r->builds[1]->receipt = false,
        ] as $modify) {
            $bad = json_decode($raw, flags: JSON_THROW_ON_ERROR);
            $modify($bad);
            try {
                verifyDeployment($bad, $format, $log);
            } catch (RuntimeException) {
                ++$rejected;
                continue;
            }
            throw new LogicException("Accepted altered $format report");
        }
        $checks[$format] = compact('proof', 'report');
        echo "Verified $format installation and upgrade\n";
    }
    [$dir, $log, $proof] = deploymentRecords($root, 'linux-x64', 'packages', [
        52636376737, 162887035718, 18193989887, '7587385c10f75c1ee60b06259ca3e3fadc145441f8013fae55c6dc123b22ab04',
        '1013a82e25b8daf7606919ae9c41de9b08d2b5ee', '6770ddbce7e81898d0032c76ecf61020c409e4ee']);
    $bench = readJson("$dir/bench6/verified/bench6.json");
    ensure($bench->source == $source && $bench->result->sdk === '5727e7f5d062e8556dbbcf81ed115a118ff8a3bfe963d2c0fd7c57ce6eb4bf27'
        && count((array) $proof->files) === 7 && substr_count($log, 'Z [GNUPG:] VALIDSIG ') === 5
        && substr_count($log, 'Z [GNUPG:] BADSIG ') === 5, 'Wrong SDK or signature counts');
    $formats = [];
    foreach (['appimage', 'deb', 'flatpak', 'pacman', 'rpm'] as $format) {
        $path = "formats/$format.json";
        $row = $formats[$format] = readJson("$dir/$path");
        ensure($row->format === $format && rcHash($row->sha256) && rcHash($row->runtime)
            && $row->extract === 'PASS' && $row->signature === 'PASS' && $row->tamper === 'PASS'
            && $row->sandbox === ($format === 'flatpak' ? 'PASS' : 'N/A'), "Wrong $format result");
        deploymentLine($log, $proof->files->$path . "  ./$format.json");
        deploymentLine($log, "PASS $format extracted runtime: Count: 2");
    }
    deploymentLine($log, 'PASS Flatpak sandbox: Count: 2');
    ensure(count(array_unique(array_column($formats, 'runtime'))) === 1
        && count(array_unique(array_column($formats, 'sha256'))) === 5 && $rejected === 10, 'Different runtimes or missing checks');
    echo "Verified five Linux formats: $row->runtime, $rejected altered installer reports rejected\n";
    $checks['linux-x64'] = compact('proof', 'formats');
    return compact('checks', 'rejected');
}
