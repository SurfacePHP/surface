#!/usr/bin/env bash
# Run a disposable loopback peer next to the host fixture or simulator.
# Only the public test root enters the disposable project.
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && -d "$RUNNER_TEMP/mobile" ]]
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
trap 'kill "$server" 2>/dev/null || true' EXIT
for attempt in {1..100}; do
    [[ -f "$ready" ]] && break
    kill -0 "$server"
    sleep 0.1
done
[[ -f "$ready" ]]
"$@"
wait "$server"
trap - EXIT
