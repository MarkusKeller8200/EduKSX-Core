#!/usr/bin/env bash
# Testplattform für macOS und Linux (docs/TESTEN.md): holt den neuesten Stand, baut den PHP-8.5-Container, installiert
# die Abhängigkeiten und startet die Dienste aus compose.test.yaml. Braucht nur Git und Docker; PHP läuft im Container.
#
#   ./testplattform.sh            pull, bauen, Dienste starten (Standard, wie «start»)
#   ./testplattform.sh test       dazu alle Suiten ausser «extern» ausführen (SQLite mit Abdeckung, dann PostgreSQL)
#   ./testplattform.sh stopp      Dienste beenden
#   ./testplattform.sh status     laufende Dienste anzeigen
#   --ohne-pull                   den Stand nicht von GitHub holen
#
# Windows: testplattform.cmd (ruft testplattform.ps1 auf).
set -euo pipefail
cd "$(dirname "$0")"

befehl=start
pull=1
for arg in "$@"; do
    case $arg in
        start | test | stopp | status) befehl=$arg ;;
        --ohne-pull) pull=0 ;;
        -h | --help) sed -n '2,10p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Unbekannt: $arg (start, test, stopp, status, --ohne-pull)" >&2; exit 2 ;;
    esac
done

compose=(docker compose -f compose.test.yaml)
dienste=(postgres mailpit mailpit-tls wiremock)

schritt() { printf '\n==> %s\n' "$*"; }
fehler() { printf '\nFehler: %s\n' "$*" >&2; exit 1; }

command -v git >/dev/null || fehler "Git fehlt."
if ! command -v docker >/dev/null; then
    fehler "Docker fehlt. Docker Desktop (https://www.docker.com/products/docker-desktop/) oder OrbStack installieren und starten."
fi
docker info >/dev/null 2>&1 || fehler "Docker läuft nicht. Docker Desktop bzw. OrbStack starten und erneut versuchen."
docker compose version >/dev/null 2>&1 || fehler "«docker compose» fehlt (Docker Compose v2 nötig)."

case $befehl in
    stopp)
        schritt "Dienste beenden"
        "${compose[@]}" --profile php down
        exit 0
        ;;
    status)
        "${compose[@]}" ps
        exit 0
        ;;
esac

if [[ $pull == 1 ]]; then
    schritt "Neuesten Stand holen ($(git rev-parse --abbrev-ref HEAD))"
    if [[ -n $(git status --porcelain) ]]; then
        echo "Hinweis: Es gibt lokale Änderungen; git pull übernimmt nur, was sich ohne Konflikt einspielen lässt."
    fi
    git pull --ff-only || fehler "git pull ging nicht ohne Merge. Lokale Änderungen sichern oder mit --ohne-pull starten."
fi
git log -1 --oneline

schritt "Test-Zertifikate prüfen"
bash tests/dienste/zertifikate.sh

schritt "PHP-Container bauen"
"${compose[@]}" --profile php build php

schritt "Abhängigkeiten installieren (composer install im Container)"
"${compose[@]}" run --rm --no-deps php composer install --no-interaction --no-progress

schritt "Dienste starten"
"${compose[@]}" up -d --wait "${dienste[@]}"

if [[ $befehl == test ]]; then
    schritt "Alle Suiten ausser «extern» (SQLite mit Abdeckung, danach PostgreSQL)"
    "${compose[@]}" run --rm php sh -c '
        composer ci:check \
        && DB_CONNECTION=pgsql php vendor/bin/phpunit --testsuite unit,feature,vertrag,integration'
    schritt "Alle Tests grün."
fi

cat <<'TEXT'

Testplattform läuft:
  PostgreSQL 18   localhost:5432   Benutzer core / core, DB core_test
  Mailpit         SMTP localhost:1025 (STARTTLS), Postfach http://localhost:8025
  Mailpit TLS     SMTP localhost:1465 (SSL/TLS),  Postfach http://localhost:8026
  WireMock        http://localhost:8080/__admin

Tests:   ./testplattform.sh test --ohne-pull
Beenden: ./testplattform.sh stopp
TEXT
