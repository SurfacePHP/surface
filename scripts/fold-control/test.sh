#!/usr/bin/env bash
set -euo pipefail
[[ "$RUNNER_ENVIRONMENT" == github-hosted && "$GITHUB_REPOSITORY" == SurfacePHP/surface ]]
if [[ "${1:-}" != --inside ]]; then
    here="$(realpath "$0")"
    tools="$ANDROID_HOME/build-tools/36.0.0"
    jar="$ANDROID_HOME/platforms/android-36/android.jar"
    work="$(mktemp -d "$RUNNER_TEMP/control-XXXXXXXX")"
    (
        cd "$(dirname "$here")"
        mkdir "$work/classes"
        javac --release 11 -classpath "$jar" -d "$work/classes" Control.java SettingsTrace.java
        "$tools/d8" --lib "$jar" --min-api 33 --output "$work" "$work/classes/dev/surfacephp/foldcontrol/"*.class
        "$tools/aapt" package -M AndroidManifest.xml -I "$jar" -F "$work/raw.apk"
        cd "$work"
        "$tools/aapt" add raw.apk classes.dex
        keytool -genkeypair -keystore control.jks -storepass android -keypass android \
            -alias control -keyalg RSA -dname CN=Control -validity 1
        "$tools/apksigner" sign --ks control.jks --ks-pass pass:android --out control.apk raw.apk
        "$tools/apksigner" verify control.apk
        sha256sum control.apk
    )
    export SURFACE_ANDROID_EMULATOR_SDK="$ANDROID_HOME" SURFACE_ANDROID_EPHEMERAL=1
    export SURFACE_ANDROID_TEST_WORK="$work/test" SURFACE_ANDROID_BOOT_TIMEOUT=480 SURFACE_ANDROID_RAM_MB=1536
    exec bash tests/run-android-emulator.sh suite bash "$here" --inside "$work/control.apk"
fi
[[ "$ANDROID_SERIAL" == emulator-5560 && "$SURFACE_ANDROID_EPHEMERAL" == 1 ]]
device=(adb -P 5038 -s emulator-5560)
shell() { "${device[@]}" shell "$@"; }
[[ "$(shell getprop ro.kernel.qemu)" == 1 && "$(shell getprop ro.build.version.sdk)" == 35 ]]
shell getprop ro.build.fingerprint
"${device[@]}" install --no-incremental --no-streaming "$2"
pkg=dev.surfacephp.foldcontrol
out="$RUNNER_TEMP/fold-control"
mkdir "$out"
missed=0
wait_for() {
    timeout 25 "${device[@]}" logcat -v brief --pid="$pid" -m 1 -e "$1" -s FoldControl
}
if [[ "${OBSERVE_SETTINGS:-false}" == true ]]; then
    # Never repeat a missing input. Each block compares an insertion into an
    # absent key to writes to existing geometry and to an existing empty key.
    # The diagnostic records the first read, a delayed read and the last layout.
    shell settings delete global display_features
    "${device[@]}" logcat -c
    shell am start -W -n "$pkg/.Control" --ez trace true
    pid="$(shell pidof "$pkg")"
    [[ "$pid" =~ ^[0-9]+$ ]]
    wait_for registered
    wait_for 'ExtensionDisplayFeatures\[  \]'
    shell dumpsys content | grep 'display_features: pid=' > "$out/observers.txt" || true
    shell cmd device_state state > "$out/device-state.txt"
    n=0
    for trial in {1..24}; do
        from=absent
        for to in hinge flat hinge empty hinge absent; do
            case "$to" in
                hinge) shell settings put global display_features 'hinge-[530,0,550,2400]-flat' ;;
                flat) shell settings put global display_features 'fold-[540,0,540,2400]-flat' ;;
                empty) shell settings put global display_features "''" ;;
                absent) shell settings delete global display_features ;;
            esac
            n=$((n + 1))
            line="$(wait_for "sample=$n ")"
            expected=$to
            if [[ "$to" == absent || "$to" == empty ]]; then expected=none; fi
            [[ "$line" == *" later=$to "* ]]
            state=PASS
            if [[ "$line" != *" window=$expected "* ]]; then
                state=MISSED
                missed=$((missed + 1))
            fi
            [[ "$(shell pidof "$pkg")" == "$pid" ]]
            echo "$trial $from $to $state ${line#*sample=}" | tee -a "$out/results.txt"
            from=$to
        done
    done
    "${device[@]}" logcat -v brief --pid="$pid" -d -s FoldControl > "$out/control.log"
    "${device[@]}" uninstall "$pkg"
    [[ "$n" == 144 && "$(wc -l < "$out/results.txt")" == "$n" ]]
    awk '{print $2, $3, $4, $6, $7, $9}' "$out/results.txt" | sort | uniq -c
    echo "Control: $missed of $n layouts missing at 350 ms"
    exit "$((missed != 0))"
fi
if [[ "${COMPARE_EMPTY:-false}" == true ]]; then
    # Repeat the cold insertion and value change in a process with no Settings
    # reads or extra observer. Retain the original 25 s deadline on every step.
    shell settings delete global display_features
    "${device[@]}" logcat -c
    shell am start -W -n "$pkg/.Control"
    pid="$(shell pidof "$pkg")"
    [[ "$pid" =~ ^[0-9]+$ ]]
    wait_for registered
    wait_for 'ExtensionDisplayFeatures\[  \]'
    shell dumpsys content | grep 'display_features: pid=' > "$out/observers.txt" || true
    shell cmd device_state state > "$out/device-state.txt"
    for trial in {1..24}; do
        for initial in absent empty; do
            if [[ "$initial" == absent ]]; then
                shell settings delete global display_features
                [[ "$(shell settings get global display_features)" == null ]]
            else
                shell settings put global display_features "''"
                [[ -z "$(shell settings get global display_features)" ]]
            fi
            if [[ "$trial" != 1 || "$initial" != absent ]]; then
                wait_for 'ExtensionDisplayFeatures\[  \]'
            fi
            "${device[@]}" logcat -c
            hinge='hinge-[530,0,550,2400]-flat'
            shell settings put global display_features "$hinge"
            [[ "$(shell settings get global display_features)" == "$hinge" ]]
            before=$SECONDS
            if wait_for 'Rect\(530, 0 - 550, 2400\), type=HINGE, state=FLAT'; then
                result=PASS
            else
                [[ $? == 124 && "$(shell settings get global display_features)" == "$hinge" ]]
                result=FAIL
                missed=$((missed + 1))
            fi
            elapsed=$((SECONDS - before))
            [[ "$(shell pidof "$pkg")" == "$pid" ]]
            echo "$trial $initial $result $pid $elapsed" | tee -a "$out/results.txt"
            # Require a real layout distinct from both the previous and next
            # states. It does not turn the preceding timeout into a success.
            shell settings put global display_features 'fold-[540,0,540,2400]-flat'
            wait_for 'Rect\(540, 0 - 540, 2400\), type=FOLD, state=FLAT'
            [[ "$(shell pidof "$pkg")" == "$pid" ]]
            "${device[@]}" logcat -v brief --pid="$pid" -d -s FoldControl > "$out/$trial-$initial.log"
            "${device[@]}" logcat -c
        done
    done
    shell settings delete global display_features
    "${device[@]}" uninstall "$pkg"
    awk '{print $2, $3}' "$out/results.txt" | sort | uniq -c
    [[ "$(wc -l < "$out/results.txt")" == 48 && "$missed" == 0 ]]
    exit
fi
for trial in {1..6}; do
    for initial in absent flat; do
        shell am force-stop "$pkg"
        if [[ "$initial" == absent ]]; then
            shell settings delete global display_features
            pattern='ExtensionDisplayFeatures\[  \]'
        else
            shell settings put global display_features 'fold-[540,0,540,2400]-flat'
            pattern='type=FOLD, state=FLAT'
        fi
        "${device[@]}" logcat -c
        shell am start -W -n "$pkg/.Control"
        pid="$(shell pidof "$pkg")"
        [[ "$pid" =~ ^[0-9]+$ ]]
        wait_for registered
        wait_for "$pattern"
        file="$out/$trial-$initial"
        hinge='hinge-[530,0,550,2400]-flat'
        shell settings put global display_features "$hinge"
        [[ "$(shell settings get global display_features)" == "$hinge" ]]
        if wait_for 'Rect\(530, 0 - 550, 2400\), type=HINGE, state=FLAT'; then
            result=PASS
        else
            [[ $? == 124 && "$(shell pidof "$pkg")" == "$pid" && "$(shell settings get global display_features)" == "$hinge" ]]
            result=FAIL
            missed=$((missed + 1))
            shell dumpsys content | grep 'display_features: pid=' > "$file.observers" || true
            # Keep the original failure; a second geometry is diagnostic only.
            shell settings put global display_features 'hinge-[524,0,556,2400]-flat'
            wait_for 'Rect\(524, 0 - 556, 2400\), type=HINGE, state=FLAT'
        fi
        "${device[@]}" logcat -v brief --pid="$pid" -d -s FoldControl > "$file.log"
        grep -q 'layout ' "$file.log"
        echo "$trial $initial $result $pid" | tee -a "$out/results.txt"
    done
done
shell settings delete global display_features
"${device[@]}" uninstall "$pkg"
[[ "$(wc -l < "$out/results.txt")" == 12 && "$missed" == 0 ]]
