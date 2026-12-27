#!/usr/bin/env bash
set -euo pipefail
stage="${1:?SDK directory required}"
here="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
php "$here/stage-ios.php" "$stage/ios-builder.tar.gz"
install -m 755 "$here/build-ios.sh" "$stage/"
