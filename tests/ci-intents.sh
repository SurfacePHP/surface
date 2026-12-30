#!/usr/bin/env bash
set -euo pipefail
if [[ $# == 0 ]]; then
    [[ "$GITHUB_ACTIONS" == true && "$RUNNER_ENVIRONMENT" == github-hosted && "$RUNNER_OS" == Linux &&
        "$GITHUB_REPOSITORY" == SurfacePHP/surface && "$GITHUB_REF_NAME" == ci/v1-intents && "$UID" -ne 0 ]]
    exec sudo -n /usr/bin/unshare --net /bin/bash -euc '
        /usr/sbin/ip link set lo up
        exec /usr/bin/setpriv --reuid="$1" --regid="$2" --init-groups --bounding-set=-all \
            --inh-caps=-all --ambient-caps=-all --no-new-privs -- /usr/bin/env -i "${@:3}"
    ' ci "$UID" "$(id -g)" "HOME=$HOME" "PATH=$PATH" "LANG=C.UTF-8" \
        "ANDROID_HOME=$ANDROID_HOME" "JAVA_HOME=$JAVA_HOME" "DRIVER=$DRIVER" /bin/bash "$0" "$(readlink /proc/self/ns/net)"
fi
[[ $# == 1 && "$UID" -ne 0 && "$(readlink /proc/self/ns/net)" != "$1" && -w /dev/kvm ]]
SURFACE_TEST_LOOPBACK_NS="$(readlink /proc/self/ns/net)"
export SURFACE_TEST_LOOPBACK_NS
bash tests/loopback-only.sh true
umask 077
export COMPOSER_DISABLE_NETWORK=1 OMP_THREAD_LIMIT=1 MAGICK_THREAD_LIMIT=1
export SURFACE_ANDROID_EMULATOR_SDK="$ANDROID_HOME" ANDROID_SDK_ROOT="$ANDROID_HOME"
export SURFACE_ANDROID_BOOT_TIMEOUT=480 SURFACE_ANDROID_RAM_MB=1536 SURFACE_ANDROID_EPHEMERAL=1
if [[ "$DRIVER" == observed ]]; then
    # Replay the exact caller-only frame and contact sheets from earlier
    # public emulators before sending any new intents.
    script="$(mktemp)"
    trap 'rm -f -- "$script"' EXIT
    cat > "$script" <<'PHP'
<?php
require 'tests/ocr.php';
require 'tests/calendar-window.php';
$activity = 'com.google.android.contacts/com.google.android.apps.contacts.editorlite.ContactsEditorlite';
$image = static function (string $zip, int $trial, string $name): array {
    $path = "$trial/profiles/android-plugins-main/intents/$name.png";
    $file = workspace('contact') . '/frame.png';
    $bytes = output(['unzip', '-p', "$zip.zip", $path]);
    ensure(file_put_contents($file, $bytes) === strlen($bytes)
        && array_slice(getimagesize($file), 0, 3) === [1080, 2400, IMAGETYPE_PNG], 'Unexpected Android frame');
    return words($file);
};
$frame = $image('18245155390', 2, 'failure');
ensure(str_contains(textOf($frame), 'Pending')
    && !intentReady('Contact', $activity, $activity, intentText('Contact', $frame)), 'Accepted caller before editor');
foreach ([1, 2, 3] as $trial) {
    $history = json_decode(output(['unzip', '-p', '18250431435.zip',
        "$trial/profiles/android-plugins-main/intents/Contact.json"]), true, flags: JSON_THROW_ON_ERROR);
    ensure(array_is_list($history) && count($history) > 1 && count($history) <= 64, 'Incomplete contact history');
    $last = array_key_last($history);
    ensure($history[$last]['before'] === $activity && $history[$last]['after'] === $activity
        && $history[$last]['ready'] === false, 'Missing stalled contact editor');
    foreach (['18250126250' => 'Contact-result', '18250431435' => "Contact-$last"] as $id => $name) {
        $frame = $image((string) $id, $trial, $name);
        ensure(str_contains(textOf($frame), 'Pending') && !intentReady('Contact', $activity, $activity, textOf($frame))
            && intentReady('Contact', $activity, $activity, intentText('Contact', $frame)), "Missing sheet $trial/$name");
    }
    $text = textOf($image('18250126250', $trial, 'selected'));
    ensure(preg_match('/\bSurface Probe 555-?0100\b/', $text) && !str_contains($text, 'Pending'), 'Invalid readback');
}
echo "PASS archived caller, six compact contact sheets and three PHP readbacks\n";
PHP
    php "$script"
else
    [[ "$DRIVER" == original ]]
fi
mkdir observations
status=0
for trial in 1 2 3; do
    out="$PWD/observations/$trial"
    php tests/acceptance.php "$PWD/candidate/release" --platform android --report "$out" \
        --profile plugins --profiles-only --package calendar || status=1
    dir="$out/profiles/android-plugins-main"
    if [[ -f "$dir/results.json" ]]; then
        jq -c '.cases | map_values({status,seconds,testSha256,logSha256})' "$dir/results.json"
        for file in "$dir"/{intents,providers}/calendar.json; do
            if [[ -f "$file" ]]; then jq -c . "$file"; fi
        done
    fi
done
exit "$status"
