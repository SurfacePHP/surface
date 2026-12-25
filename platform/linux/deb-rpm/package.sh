#!/usr/bin/env bash
set -euo pipefail

if [[ $# != 6 ]]; then
    echo "Usage: $0 <deb|rpm> <bundle> <output-file> <app-id> <version> <label>" >&2
    exit 2
fi

format=$1
bundle=$2
output=$3
app_id=$4
version=$5
label=$6

fail() {
    echo "package: $*" >&2
    exit 1
}

[[ $format == deb || $format == rpm ]] || fail "Unknown format: $format"
[[ $app_id =~ ^[a-zA-Z0-9][a-zA-Z0-9.+-]+$ ]] || fail "Invalid app id: $app_id"
[[ $version =~ ^[0-9][a-zA-Z0-9.+~-]*$ ]] || fail "Invalid version: $version"
[[ -n $label && $label != *$'\n'* && $label != *$'\r'* ]] || fail "Invalid app label"
[[ ! -e $output && ! -L $output ]] || fail "Output already exists: $output"
[[ -x $bundle/surface ]] || fail "Bundle has no executable surface launcher"
for directory in app lib sdk; do
    [[ -d $bundle/$directory ]] || fail "Bundle is missing $directory/"
done

case "$(uname -m)" in
    x86_64) deb_arch=amd64; rpm_arch=x86_64 ;;
    aarch64) deb_arch=arm64; rpm_arch=aarch64 ;;
    *) fail "Unsupported Linux architecture: $(uname -m)" ;;
esac

if [[ $format == deb ]]; then
    command -v dpkg-deb >/dev/null || fail "dpkg-deb is required (see README.md)"
else
    command -v rpmbuild >/dev/null || fail "rpmbuild is required (see README.md)"
fi

package_name=${app_id,,}
if [[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+-(beta|rc)\.[1-9][0-9]*$ ]]; then
    # Both Debian and RPM sort a tilde before the corresponding final release.
    version="${version/-/\~}"
fi
umask 022
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
stage="$work/stage"
mkdir -p "$stage/opt/$app_id" "$stage/usr/bin" "$stage/usr/share/applications"
cp -a -- "$bundle/." "$stage/opt/$app_id/"
chmod -R a+rX,go-w "$stage/opt/$app_id"

cat > "$stage/usr/bin/$app_id" <<EOF
#!/bin/sh
exec "/opt/$app_id/surface" "\$@"
EOF
chmod 755 "$stage/usr/bin/$app_id"

desktop_label=${label//\\/\\\\}
cat > "$stage/usr/share/applications/$app_id.desktop" <<EOF
[Desktop Entry]
Type=Application
Name=$desktop_label
Exec=/usr/bin/$app_id
Terminal=false
Categories=Utility;
EOF

mkdir -p -- "$(dirname -- "$output")"

if [[ $format == deb ]]; then
    dependencies='bash, coreutils, libc6, libgcc-s1, libstdc++6'
    if [[ -f "$bundle/app/surface.web.json" ]]; then
        dependencies+=', libgtk-3-0t64 | libgtk-3-0, libwebkit2gtk-4.1-0'
    else
        dependencies+=', libgtk-4-1, libgstreamer1.0-0, gstreamer1.0-plugins-base, libgl1'
        [[ -f "$bundle/without-webview" ]] || dependencies+=', libwebkitgtk-6.0-4'
    fi
    mkdir -p "$stage/DEBIAN"
    cat > "$stage/DEBIAN/control" <<EOF
Package: $package_name
Version: $version
Architecture: $deb_arch
Maintainer: $package_name
Depends: $dependencies
Description: $label
EOF
    dpkg-deb --root-owner-group --build "$stage" "$work/package.deb"
    mv -nT -- "$work/package.deb" "$output"
    [[ ! -e "$work/package.deb" ]] || fail "Output already exists: $output"
else
    dependencies='bash, coreutils, glibc, libgcc, libstdc++'
    if [[ -f "$bundle/app/surface.web.json" ]]; then
        dependencies+=', gtk3, webkit2gtk4.1'
    else
        dependencies+=', gtk4, gstreamer1, gstreamer1-plugins-base, mesa-libGL'
        [[ -f "$bundle/without-webview" ]] || dependencies+=', webkitgtk6.0'
    fi
    rpm_version="${version//-/\~}"
    rpm_label=${label//%/%%}
    export SURFACE_PACKAGE_STAGE="$stage"
    mkdir -p "$work/rpm"
    cat > "$work/package.spec" <<EOF
Name: $package_name
Version: $rpm_version
Release: 1
Summary: $rpm_label
License: Unknown
BuildArch: $rpm_arch
AutoReqProv: no
Requires: $dependencies

%description
$rpm_label

%install
mkdir -p "%{buildroot}"
cp -a "\$SURFACE_PACKAGE_STAGE/." "%{buildroot}/"

%files
%defattr(-,root,root,-)
/opt/$app_id
/usr/bin/$app_id
/usr/share/applications/$app_id.desktop
EOF
    rpmbuild -bb --nodeps --define "_topdir $work/rpm" \
        --define '_rpmformat 4' \
        --define '__os_install_post %{nil}' \
        --define '__debug_install_post %{nil}' \
        --define '_enable_debug_packages 0' \
        "$work/package.spec"
    packages=("$work"/rpm/RPMS/*/*.rpm)
    [[ ${#packages[@]} == 1 && -f ${packages[0]} ]] || fail "Expected one RPM artifact"
    mv -nT -- "${packages[0]}" "$output"
    [[ ! -e "${packages[0]}" ]] || fail "Output already exists: $output"
fi
