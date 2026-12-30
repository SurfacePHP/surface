<?php

declare(strict_types=1);

require_once __DIR__ . '/../scripts/verify-build.php';

// Fail in the producing job if the observed state cannot be reproduced from
// its files. The observer still obtains and checks the original uploads on
// a separate host, including their identity and complete inventory.
ensure($argc === 2 && in_array($argv[1], ['plugins', 'android-plugins'], true), 'Expected a plugin suite');
$dir = ROOT . '/observations/profiles';
$archive = ROOT . '/candidate/release/surface-sdk-linux-x64.zip';
$input = readJson(ROOT . '/observations/input.json');
$profile = readJson("$dir/results.json");
$android = $argv[1] === 'android-plugins';
ensure(
    !getenv('GITHUB_TOKEN')
    && !getenv('GH_TOKEN')
    && $input->suite === $argv[1]
    && $input->sha === trim(output(['git', 'rev-parse', 'HEAD'], ROOT))
    && $input->sdk === $profile->sdkSha256
    && $input->sdk === (new RcStream())->digest($archive)
    && $input->test === hash_file('sha256', __DIR__ . '/ci-installed.sh')
    && $profile->profiles === ['plugins']
    && $profile->targets === [$android ? 'android' : 'linux']
    && $profile->tests->install->status === 'PASS',
    'Different plugin capture inputs',
);
if ($android) {
    $sdk = apkFile($archive);
    try {
        $runtime = androidRuntimeDigest(rcAndroidRuntime($sdk));
    } finally {
        $sdk->close();
    }
    verifyAndroidComponents("$dir/profiles", $profile, $runtime);
    verifyAndroidIntents("$dir/profiles", $profile, $runtime);
} else {
    verifyDocumentCapture("$dir/profiles", $archive);
}
echo "PASS plugin captures: $argv[1]\n";
