#!/usr/bin/env bash
# Offline integration check: a Java plugin consumes three local library formats.
set -euo pipefail
template="$(realpath "${1:?Pass the SDK android template directory}")"
tests="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
sdk="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-$HOME/Android/Sdk}}"
tools="$sdk/build-tools/36.0.0"
if [[ -f "$template/runtime.json" ]]; then
    # Every full SDK has exactly the two compile-time host interfaces.
    diff -u <(printf '%s\n' 'dev/surfacephp/app/SurfacePlugin$WindowProtection.class' \
        'dev/surfacephp/app/SurfacePlugin.class') \
        <(unzip -Z1 "$template/host-api.jar" | grep -v '/$' | LC_ALL=C sort)
fi
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
cd "$work"
pkg=app/vendor/example/fixture
mkdir -p "$pkg/android" app/vendor/composer aar/{assets,res/values} dex
echo '<?php require getenv("SURFACE_AUTOLOAD");' > app/app.php
cat > app/vendor/composer/installed.json <<'JSON'
{"packages":[{"name":"example/fixture","extra":{"surfacephp":{"plugin":"fixture","android":{
  "class":"example.Fixture","sources":"android","libraries":["value.jar","label.aar","extra.dex"],
  "metadata":{"example.fixture":{"env":"SURFACE_FIXTURE_KEY"}}
}}}}]}
JSON
cat > "$pkg/android/Fixture.java" <<'JAVA'
package example;
public class Fixture implements dev.surfacephp.app.SurfacePlugin {
    public void call(android.app.Activity a, String op, org.json.JSONObject args,
                     java.util.function.Consumer<org.json.JSONObject> done) {
        a.setTitle(Value.text() + Label.text());
    }
}
JAVA
for name in Value Label Extra; do
    echo "package example; public class $name { public static String text() { return \"$name\"; } }" > "$name.java"
    javac --release 11 -d "$name" "$name.java"
done
jar cf "$pkg/value.jar" -C Value .
jar cf aar/classes.jar -C Label .
echo '<manifest xmlns:android="http://schemas.android.com/apk/res/android" package="example.label">
  <uses-permission android:name="android.permission.VIBRATE"/>
  <application><meta-data android:name="example.label" android:value="@string/lib_label"/></application>
</manifest>' > aar/AndroidManifest.xml
echo '<resources><string name="lib_label">Library label</string></resources>' > aar/res/values/strings.xml
echo 'int string lib_label 0x0' > aar/R.txt
echo "fixture asset" > aar/assets/library.txt
jar cf "$pkg/label.aar" -C aar .
"$tools/d8" --min-api 33 --output dex Extra/example/Extra.class
cp dex/classes.dex "$pkg/extra.dex"
export SURFACE_ANDROID_PROJECT="$work/app" SURFACE_ANDROID_OUTPUT="$work/test.apk"
export SURFACE_ANDROID_APP_ID=dev.surfacephp.libraries SURFACE_ANDROID_LABEL=Libraries
export GRADLE=/nonexistent SURFACE_FIXTURE_KEY=sample
bash "$template/build-apk.sh"
unzip -p test.apk assets/library.txt | grep -Fx 'fixture asset'
if unzip -Z1 test.apk | grep -E 'vendor/example/fixture/.*\.(jar|aar|dex)$|(^|/)host-api\.jar$'; then
    echo 'Build-only archives leaked into PHP assets' >&2
    exit 1
fi
"$tools/aapt" dump xmltree test.apk AndroidManifest.xml > manifest.txt
grep -F 'example.label' manifest.txt
grep -F 'sample' manifest.txt
grep -F 'android.permission.VIBRATE' manifest.txt
python3 -B - "$tests" "$template" <<'PY'
from pathlib import Path
import sys
import zipfile

sys.path.insert(0, sys.argv[1])
from android_build import template_runtime, verify_dex, verify_runtime

apk = Path("test.apk")
with zipfile.ZipFile(apk) as archive:
    count = verify_dex(archive, ["example." + name for name in ("Value", "Label", "Extra", "Fixture")], scanner=False)
payload = verify_runtime(apk, template_runtime(Path(sys.argv[2])))
print("Verified one definition for each host and plugin class across", count, "DEX files; runtime:", payload or "legacy")
PY
