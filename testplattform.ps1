# Testplattform für Windows (docs/TESTEN.md): holt den neuesten Stand, baut den PHP-8.5-Container, installiert
# die Abhängigkeiten und startet die Dienste aus compose.test.yaml. Braucht nur Git und Docker Desktop; PHP und
# OpenSSL laufen im Container.
#
#   testplattform.cmd            pull, bauen, Dienste starten (Standard, wie «start»)
#   testplattform.cmd test       dazu alle Suiten ausser «extern» ausführen (SQLite mit Abdeckung, dann PostgreSQL)
#   testplattform.cmd stopp      Dienste beenden
#   testplattform.cmd status     laufende Dienste anzeigen
#   -OhnePull                    den Stand nicht von GitHub holen
#
# macOS und Linux: ./testplattform.sh
param(
    [ValidateSet('start', 'test', 'stopp', 'status')]
    [string] $Befehl = 'start',
    [switch] $OhnePull
)
$ErrorActionPreference = 'Stop'
Set-Location -LiteralPath $PSScriptRoot

$composeDatei = 'compose.test.yaml'
$dienste = @('postgres', 'mailpit', 'mailpit-tls', 'wiremock')

function Schritt([string] $text) { Write-Host "`n==> $text" -ForegroundColor Cyan }
function Fehler([string] $text) { Write-Host "`nFehler: $text" -ForegroundColor Red; exit 1 }
function Ausfuehren([string] $exe, [string[]] $argumente, [string] $meldung) {
    & $exe @argumente
    if ($LASTEXITCODE -ne 0) { Fehler $meldung }
}
function Compose([string[]] $argumente, [string] $meldung) {
    Ausfuehren 'docker' (@('compose', '-f', $composeDatei) + $argumente) $meldung
}

if (-not (Get-Command git -ErrorAction SilentlyContinue)) { Fehler 'Git fehlt (https://git-scm.com/download/win).' }
if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    Fehler 'Docker fehlt. Docker Desktop installieren (https://www.docker.com/products/docker-desktop/) und starten.'
}
docker info *> $null
if ($LASTEXITCODE -ne 0) { Fehler 'Docker läuft nicht. Docker Desktop starten und erneut versuchen.' }
docker compose version *> $null
if ($LASTEXITCODE -ne 0) { Fehler '«docker compose» fehlt (Docker Compose v2 nötig).' }

switch ($Befehl) {
    'stopp' {
        Schritt 'Dienste beenden'
        Compose @('--profile', 'php', 'down') 'Dienste liessen sich nicht beenden.'
        exit 0
    }
    'status' {
        Compose @('ps') 'Status nicht lesbar.'
        exit 0
    }
}

if (-not $OhnePull) {
    $branch = git rev-parse --abbrev-ref HEAD
    Schritt "Neuesten Stand holen ($branch)"
    if (git status --porcelain) {
        Write-Host 'Hinweis: Es gibt lokale Änderungen; git pull übernimmt nur, was sich ohne Konflikt einspielen lässt.'
    }
    Ausfuehren 'git' @('pull', '--ff-only') 'git pull ging nicht ohne Merge. Lokale Änderungen sichern oder mit -OhnePull starten.'
}
git log -1 --oneline

Schritt 'PHP-Container bauen'
Compose @('--profile', 'php', 'build', 'php') 'PHP-Container liess sich nicht bauen.'

# Die Zertifikate erzeugt dasselbe Skript wie unter macOS, aber im Container (Windows hat kein bash/openssl).
Schritt 'Test-Zertifikate prüfen'
Compose @('run', '--rm', '--no-deps', 'php', 'bash', 'tests/dienste/zertifikate.sh') 'Test-Zertifikate liessen sich nicht erzeugen.'

Schritt 'Abhängigkeiten installieren (composer install im Container)'
Compose @('run', '--rm', '--no-deps', 'php', 'composer', 'install', '--no-interaction', '--no-progress') 'composer install ist fehlgeschlagen.'

Schritt 'Dienste starten'
Compose (@('up', '-d', '--wait') + $dienste) 'Dienste liessen sich nicht starten.'

if ($Befehl -eq 'test') {
    Schritt 'Alle Suiten ausser «extern» (SQLite mit Abdeckung, danach PostgreSQL)'
    Compose @('run', '--rm', 'php', 'sh', '-c',
        'composer ci:check && DB_CONNECTION=pgsql php vendor/bin/phpunit --testsuite unit,feature,vertrag,integration') 'Tests fehlgeschlagen.'
    Schritt 'Alle Tests grün.'
}

Write-Host @'

Testplattform läuft:
  PostgreSQL 18   localhost:5432   Benutzer core / core, DB core_test
  Mailpit         SMTP localhost:1025 (STARTTLS), Postfach http://localhost:8025
  Mailpit TLS     SMTP localhost:1465 (SSL/TLS),  Postfach http://localhost:8026
  WireMock        http://localhost:8080/__admin

Tests:   testplattform.cmd test -OhnePull
Beenden: testplattform.cmd stopp
'@
