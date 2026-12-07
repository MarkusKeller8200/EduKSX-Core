#!/usr/bin/env bash
# Test-Zertifikate für SMTP mit TLS (#99): eigene Zertifizierungsstelle und Serverzertifikat für Mailpit unter
# build/test-tls/. Nur für Tests; wird bei jedem Lauf neu erzeugt, wenn es fehlt oder in weniger als 7 Tagen abläuft.
set -euo pipefail
cd "$(dirname "$0")/../.."
dir=build/test-tls
mkdir -p "$dir"
if [[ -f $dir/server.crt ]] && openssl x509 -checkend 604800 -noout -in "$dir/server.crt" >/dev/null 2>&1; then
    exit 0
fi
openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=EduKSX Test-CA" \
    -keyout "$dir/ca.key" -out "$dir/ca.crt" 2>/dev/null
openssl req -newkey rsa:2048 -nodes -subj "/CN=localhost" -keyout "$dir/server.key" -out "$dir/server.csr" 2>/dev/null
printf 'subjectAltName=DNS:localhost,DNS:mailpit,DNS:mailpit-tls,IP:127.0.0.1\nextendedKeyUsage=serverAuth\n' > "$dir/server.ext"
openssl x509 -req -in "$dir/server.csr" -CA "$dir/ca.crt" -CAkey "$dir/ca.key" -CAcreateserial -days 30 \
    -extfile "$dir/server.ext" -out "$dir/server.crt" 2>/dev/null
chmod 644 "$dir"/*.crt "$dir"/*.key
echo "Test-Zertifikate in $dir erzeugt."
