#!/usr/bin/env bash
# Run a disposable loopback peer next to the host fixture or simulator.
# Only the public test root enters the disposable project.
set -euo pipefail
local_root=''
if [[ "${1:-}" == local ]]; then
    # No simulator or real provider calls. The loopback namespace keeps the
    # fixed test port private and prevents Composer from contacting a registry.
    [[ $# == 1 && "$UID" -ne 0 && "$(uname -s)" == Linux &&
       "$(ip -o link show | cut -d: -f2)" == ' lo' && -z "$(ip route show)" ]] ||
        { echo 'Run through bash tests/loopback-only.sh on Linux' >&2; exit 2; }
    [[ -f vendor/autoload.php ]] ||
        { echo 'Run composer install from the repository root before the offline test' >&2; exit 2; }
    umask 077
    local_root="$(mktemp -d "${TMPDIR:-/tmp}/surface-mobile-XXXXXXXX")"
    trap 'rm -rf -- "$local_root"' EXIT
    export RUNNER_TEMP="$local_root" HOME="$local_root/home" COMPOSER_HOME="$local_root/composer"
    export TZ=UTC TMPDIR="$local_root" COMPOSER_DISABLE_NETWORK=1
    mkdir "$HOME"
    php -d date.timezone=UTC scripts/package-catalog.php "$local_root/catalog" --group mirrors --dev-client tools/local-dev-client
    php -d date.timezone=UTC scripts/package-catalog.php "$local_root/extra" --group embedded
    php packages/managed.php "$local_root" \
        "$(sha256sum "$local_root/catalog/catalog.json" | cut -d' ' -f1)" \
        "$(sha256sum "$local_root/extra/catalog.json" | cut -d' ' -f1)" "$local_root/mobile"
    php scripts/mobile.php android "$local_root/mobile"
    php scripts/mobile.php ios "$local_root/mobile"
    set -- fixture php packages/mobile/test.php "$local_root/mobile"
else
    [[ "${GITHUB_ACTIONS:-}" == true && -d "$RUNNER_TEMP/mobile" ]]
fi
work="$RUNNER_TEMP/mobile-tls"
if [[ "$1" == fixture ]]; then
    (
        umask 077
        mkdir "$work"
        cd "$work"
        cat > tls.cnf <<'EOF'
[req]
distinguished_name = dn
[dn]
[ca]
basicConstraints = critical,CA:TRUE
keyUsage = critical,keyCertSign,cRLSign
[leaf]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = IP:127.0.0.1
EOF
        openssl req -new -x509 -newkey rsa:2048 -nodes -days 2 -sha256 -config tls.cnf \
            -extensions ca -subj /CN=SurfaceProbeRoot -keyout root.key -out root.crt
        openssl req -new -newkey rsa:2048 -nodes -config tls.cnf -subj /CN=127.0.0.1 \
            -keyout leaf.key -out leaf.csr
        openssl x509 -req -in leaf.csr -CA root.crt -CAkey root.key -set_serial 2 -days 2 -sha256 \
            -extfile tls.cnf -extensions leaf -out leaf.crt
        openssl verify -CAfile root.crt -purpose sslserver -verify_ip 127.0.0.1 leaf.crt
        openssl x509 -in leaf.crt -noout -dates
        rm root.key
        cp root.crt "$RUNNER_TEMP/mobile/probe-ca.txt"
    )
else
    [[ "$1" == android || "$1" == ios ]]
fi
ready="$work/$1.ready"
shift
php packages/mobile/peer.php "$work" "$ready" &
server=$!
cleanup() {
    if [[ -n "${server:-}" ]]; then
        kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    if [[ -n "${local_root:-}" ]]; then rm -rf -- "$local_root"; fi
}
trap cleanup EXIT
for attempt in {1..100}; do
    [[ -f "$ready" ]] && break
    kill -0 "$server"
    sleep 0.1
done
[[ -f "$ready" ]]
"$@"
status=0
wait "$server" || status=$?
unset server
exit "$status"
