#!/usr/bin/env bash
# Alle Suiten ausser «extern» mit den Diensten aus compose.test.yaml (#99): SQLite mit Abdeckung je Bereich,
# danach PostgreSQL. Braucht nur Docker; PHP läuft im Container.
set -euo pipefail
cd "$(dirname "$0")/../.."
bash tests/dienste/zertifikate.sh
compose=(docker compose -f compose.test.yaml)
"${compose[@]}" up -d --wait postgres mailpit mailpit-tls wiremock
"${compose[@]}" run --rm php sh -c '
    composer install --no-interaction --no-progress \
    && composer ci:check \
    && DB_CONNECTION=pgsql php vendor/bin/phpunit --testsuite unit,feature,vertrag,integration'
