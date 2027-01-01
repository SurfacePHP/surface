#!/usr/bin/env bash
set -euo pipefail
test "$RUNNER_ENVIRONMENT" = github-hosted
test "$(git -C upstream rev-parse HEAD)" = "$SDK_SHA"
test "$(git -C upstream rev-parse HEAD^{tree})" = dc48e873bda9cde98ac0ce7879c1fc37b206885b
base=repos/SurfacePHP/surface/actions
extra=repos/SurfacePHP/surface-acceptance/actions
fetch() {
  local api=$1 id=$2 sha=$3 dest=$4
  [[ $id =~ ^[1-9][0-9]+$ && $sha =~ ^[0-9a-f]{64}$ ]]
  gh api --allow-escape-sequences "$api/artifacts/$id/zip" > "$dest"
  echo "$sha  $dest" | sha256sum -c -
}
verify() {
  gh api "$1/runs/$2" | jq -e --arg workflow ".github/workflows/$3.yml" --arg sha "$4" '
    .path==$workflow and .head_sha==$sha and .head_branch=="release/1.0.0" and
    .head_repository.id==.repository.id and .repository.private==false and .conclusion=="success"'
}
verify "$base" "$SDK_RUN" rc "$SDK_SHA"
verify "$base" "$CONFIRMATION_RUN" desktop-probes "$SDK_SHA"
verify "$extra" "$SOURCE_RUN" stable-sources 78cc098b529893e7cdb341c6716654bbfb7e4e5b
verify "$extra" 53071535375 distribution 95d03511af1f7ea4fd6b0be0cdeed3d26977bbbb
verify "$extra" "$MIGRATION" upgrade 142398cdbad1af487e82513591fbe3dee2d3b210
verify "$extra" "$WINE" wine 34cf3337c0c2e8470bf724e77380f51d6cfecf7e
verify repos/SurfacePHP/studio/actions 53065859559 verify b53bc56022ef494719c41b98dd7a07a7c6dc7c35
fetch "$base" "$CONFIRMATION" "$CONFIRMATION_DIGEST" confirmation.zip
unzip -p confirmation.zip confirmation.json > confirmation.json
jq -e '.source.version=="1.0.0" and .source.branch=="release/1.0.0" and .source.sha==env.SDK_SHA and
  (.pins.sdk|tostring)==env.SDK_RUN and .pins.catalog=="29474d453427030d4b4718bf3eddb3135d1e0c19439abc699741448e969831a8"
  and (.results|keys)==["linux-x64","macos-arm64","windows-x64"]' confirmation.json
echo "Confirmed input: $(sha256sum confirmation.json)"
mkdir -p kits mobile artifacts
fetch "$extra" 18371676759 473b2aaf89b5bf03f764c248db54fbffdfe9cc9d9306407cdfae939eb6204cdb kits/SurfacePHP-catalog-main-1.0.0.zip
fetch "$extra" 18371946071 94c9ed3c6f6ba51643d58857100d284a71e4d4ed1774777da6dc02ed582dcbbc kits/SurfacePHP-catalog-extra-1.0.0.zip
for part in main extra; do unzip -q "kits/SurfacePHP-catalog-$part-1.0.0.zip" -d "$part"; done
echo '2288211db49a83ab6d56814381bc586e69f41ae1db18be4a2c187ee5971df701  extra/catalog/catalog.json' | sha256sum -c -
for platform in linux-x64 windows-x64 macos-arm64; do
  case $platform in
    linux-x64) job=linux-sdk ;;
    windows-x64) job=windows-sdk ;;
    macos-arm64) job=macos-native-smoke ;;
  esac
  name="SurfacePHP-1.0.0-$platform"
  jq -e --arg key "$platform" --arg file "$name.zip" '.results[$key]|select(.archive.name==$file)' confirmation.json > receipt.json
  fetch "$base" "$(jq -er .origin.artifact.id receipt.json)" "$(jq -er '.origin.artifact.digest|ltrimstr("sha256:")' receipt.json)" "$platform.zip"
  unzip -q "$platform.zip" "$name.zip" -d kits
  echo "$(jq -er .archive.sha256 receipt.json)  kits/$name.zip" | sha256sum -c -
  unzip -q "kits/$name.zip" -d "artifacts/$job"
  mv "artifacts/$job/$name" "artifacts/$job/release"
  dir="artifacts/$job/release"
  echo "$(jq -er .archive.checksums receipt.json)  $dir/SHA256SUMS" | sha256sum -c -
  (cd "$dir" && sha256sum --strict --quiet -c SHA256SUMS)
  diff -qr main/catalog "$dir/catalog"
  jq -e '.source.sha==env.SDK_SHA and .sdk=="1.0.0" and .studio=="1.0.0" and .go=="1.0.0" and
    .["dev-client"]=="1.0.0" and .channel=="stable" and (.plugins|length)==84 and all(.plugins[]; .=="1.0.0")' "$dir/versions.json"
done
gh api "$base/runs/$SDK_RUN/artifacts?per_page=100" > artifacts.json
for key in linux-sdk ios-native-smoke; do
  jq -e --arg key "$key" '[.artifacts[]|select(.name==$key and .expired==false and .workflow_run.head_sha==env.SDK_SHA)]|select(length==1)|.[0]' artifacts.json > input.json
  fetch "$base" "$(jq -er .id input.json)" "$(jq -er '.digest|ltrimstr("sha256:")' input.json)" "$key.zip"
done
unset GH_TOKEN
unzip -q linux-sdk.zip 'android/*' -d launcher
unzip -q ios-native-smoke.zip SurfaceGo.app.zip ios-verified.json -d launcher
php -d memory_limit=768M upstream/scripts/assemble-sdk-release.php 1.0.0 artifacts release
cp artifacts/windows-sdk/release/install.ps1 release/
(cd release && sha256sum *) > base.sha256
echo '5433fc039a0d403ddbedcce29a1be10016a6d4adc105b5ccc1b5a22fdc1521b8  base.sha256' | sha256sum -c -
cp kits/*.zip release/
php -d memory_limit=768M -r '
  require "upstream/scripts/rc-installed.php";
  $kit="artifacts/linux-sdk/release";
  $sdk="$kit/surface-sdk-linux-x64.zip";
  $assets=json_decode(apkFile($sdk)->getFromName("plugin-assets.json"),true,flags:JSON_THROW_ON_ERROR);
  foreach (readJson("$kit/catalog/catalog.json")->packages as $name=>$entry) $packages[basename($name)]=$entry;
  $apps=rcLaunchers("launcher/android",$kit,$sdk,$packages,$assets);
  $ios=rcIosBundle("launcher/SurfaceGo.app.zip", readJson("upstream/scripts/component-versions.json"), true, RC_MOBILE_RESOURCES);
  ensure($ios["archive"]===readJson("launcher/ios-verified.json")->go->archive,"Wrong iOS Go archive");
  foreach (["go","custom"] as $name) {
    ensure($apps->$name->versionName==="1.0.0" && $apps->$name->versionCode===2000200,"Wrong Android version");
  }'
cp launcher/android/go.apk mobile/surface-go-1.0.0.apk
cp launcher/android/custom.apk mobile/surface-dev-client-1.0.0.apk
cp launcher/SurfaceGo.app.zip mobile/surface-go-1.0.0-ios-simulator.app.zip
for file in mobile/*.apk; do
  "$ANDROID_HOME/build-tools/36.0.0/apksigner" verify "$file"
  unzip -tq "$file"
done
sha256sum --strict -c <<'HASHES'
4322097b452c7c695154333bd499168ba6e2fb7005c3bce503dcbd1dcb80d854  mobile/surface-go-1.0.0.apk
62e386e6b60cf1777bc53e0f5d77ddd975e2475c16db3b0a3d47a63c83bb168b  mobile/surface-dev-client-1.0.0.apk
ee0e0c2b78e56610c091413162d9b7e1bc827022e348e5828fad55f0191c105a  mobile/surface-go-1.0.0-ios-simulator.app.zip
HASHES
jq -e '.schema==1 and (.releases|length)==1 and .releases[0].version=="1.0.0" and
  (.releases[0].artifacts|keys)==["linux-x64","macos-arm64","windows-x64"]' release/release-index.json
cd release
test "$(find . -type f | wc -l)" -eq 85
sha256sum * > SHA256SUMS
sha256sum --strict -c SHA256SUMS
sha256sum SHA256SUMS
