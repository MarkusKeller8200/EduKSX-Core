#!/usr/bin/env bash
# Testplattform für macOS und Linux (#99, docs/TESTEN.md). Braucht nur Git und Docker (Docker Desktop läuft).
#
#   bash tests/dienste/testplattform.sh          holen (git pull), bauen, Dienste starten
#   bash tests/dienste/testplattform.sh test     dazu alle Suiten ausser «extern» (SQLite mit Abdeckung, PostgreSQL)
#   bash tests/dienste/testplattform.sh stopp    Dienste beenden
#
# Windows: tests/dienste/testplattform.ps1 (PowerShell), gleiche Befehle.
set -euo pipefail
cd "$(dirname "$0")/../.."
aktion="${1:-start}"
compose=(docker compose -f compose.test.yaml)

if [[ $aktion == stopp ]]; then
    "${compose[@]}" --profile php down
    exit 0
fi
if [[ $aktion != start && $aktion != test ]]; then
    echo "Aufruf: $0 [start|test|stopp]" >&2
    exit 2
fi

docker info >/dev/null 2>&1 || { echo "Docker läuft nicht – Docker Desktop starten." >&2; exit 1; }

echo "== Holen"
git pull --ff-only

echo "== Bauen"
"${compose[@]}" --profile php build php
"${compose[@]}" run --rm --no-deps php bash tests/dienste/zertifikate.sh
"${compose[@]}" run --rm --no-deps php composer install --no-interaction --no-progress

echo "== Dienste starten"
"${compose[@]}" up -d --wait postgres mailpit mailpit-tls wiremock

if [[ $aktion == test ]]; then
    echo "== Tests"
    "${compose[@]}" run --rm php sh -c 'composer ci:check \
        && DB_CONNECTION=pgsql php vendor/bin/phpunit --testsuite unit,feature,vertrag,integration'
fi

cat <<'TEXT'

Testplattform läuft:
  Mailpit (empfangene Testmails)   http://localhost:8025   (SSL/TLS: http://localhost:8026)
  WireMock (Attrappe Graph/Gmail)  http://localhost:8080/__admin/mappings
  PostgreSQL                       localhost:5432, Benutzer/Passwort core, Datenbank core_test
Tests:   bash tests/dienste/testplattform.sh test
Beenden: bash tests/dienste/testplattform.sh stopp
TEXT
