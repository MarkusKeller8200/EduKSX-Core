#!/usr/bin/env bash
# Composer in der CI (#536): GitHub drosselt Downloads von Paketen gelegentlich kurz (HTTP 429). Dann nach einer Pause
# erneut versuchen, höchstens dreimal. Jeder andere Fehler bricht sofort ab.
# Aufruf: composer.sh install --no-progress …
set -uo pipefail

read -r -a pausen <<< "${COMPOSER_PAUSEN:-20 60 120}"   # Sekunden vor jedem weiteren Versuch; Tests setzen 0
ausgabe="$(mktemp)"
trap 'rm -f "$ausgabe"' EXIT

versuch=0
while true; do
  composer "$@" 2>&1 | tee "$ausgabe"
  code=${PIPESTATUS[0]}
  [ "$code" -eq 0 ] && exit 0
  grep -Eq 'HTTP/[0-9.]+ 429' "$ausgabe" || exit "$code"
  if [ "$versuch" -ge "${#pausen[@]}" ]; then
    echo "::error::GitHub drosselt die Downloads weiterhin (HTTP 429), Abbruch nach $((versuch + 1)) Versuchen"
    exit "$code"
  fi
  echo "::warning::Download gedrosselt (HTTP 429), neuer Versuch in ${pausen[$versuch]} Sekunden"
  sleep "${pausen[$versuch]}"
  versuch=$((versuch + 1))
done
