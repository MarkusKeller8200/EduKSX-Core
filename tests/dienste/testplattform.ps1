# Datei mit UTF-8-BOM, damit Windows PowerShell 5.1 die Umlaute richtig liest.
# Testplattform für Windows (#99, docs/TESTEN.md). Braucht nur Git und Docker Desktop, kein PHP und keine Git Bash.
#
#   powershell -ExecutionPolicy Bypass -File tests\dienste\testplattform.ps1          holen, bauen, Dienste starten
#   powershell -ExecutionPolicy Bypass -File tests\dienste\testplattform.ps1 test     dazu alle Suiten ausser «extern»
#   powershell -ExecutionPolicy Bypass -File tests\dienste\testplattform.ps1 stopp    Dienste beenden
#
# macOS und Linux: tests/dienste/testplattform.sh, gleiche Befehle.
param(
    [ValidateSet('start', 'test', 'stopp')]
    [string]$Aktion = 'start'
)
$ErrorActionPreference = 'Stop'
Set-Location (Resolve-Path (Join-Path $PSScriptRoot '..\..'))

function Invoke-Schritt {
    param([string]$Befehl, [string[]]$Argumente)
    & $Befehl @Argumente
    if ($LASTEXITCODE -ne 0) {
        throw "Fehlgeschlagen ($LASTEXITCODE): $Befehl $($Argumente -join ' ')"
    }
}

$compose = @('compose', '-f', 'compose.test.yaml')

if ($Aktion -eq 'stopp') {
    Invoke-Schritt docker ($compose + @('--profile', 'php', 'down'))
    exit 0
}

docker info *> $null
if ($LASTEXITCODE -ne 0) {
    Write-Error 'Docker läuft nicht – Docker Desktop starten.'
    exit 1
}

Write-Host '== Holen'
Invoke-Schritt git @('pull', '--ff-only')

Write-Host '== Bauen'
Invoke-Schritt docker ($compose + @('--profile', 'php', 'build', 'php'))
Invoke-Schritt docker ($compose + @('run', '--rm', '--no-deps', 'php', 'bash', 'tests/dienste/zertifikate.sh'))
Invoke-Schritt docker ($compose + @('run', '--rm', '--no-deps', 'php', 'composer', 'install', '--no-interaction', '--no-progress'))

Write-Host '== Dienste starten'
Invoke-Schritt docker ($compose + @('up', '-d', '--wait', 'postgres', 'mailpit', 'mailpit-tls', 'wiremock'))

if ($Aktion -eq 'test') {
    Write-Host '== Tests'
    Invoke-Schritt docker ($compose + @('run', '--rm', 'php', 'sh', '-c',
        'composer ci:check && DB_CONNECTION=pgsql php vendor/bin/phpunit --testsuite unit,feature,vertrag,integration'))
}

Write-Host @'

Testplattform läuft:
  Mailpit (empfangene Testmails)   http://localhost:8025   (SSL/TLS: http://localhost:8026)
  WireMock (Attrappe Graph/Gmail)  http://localhost:8080/__admin/mappings
  PostgreSQL                       localhost:5432, Benutzer/Passwort core, Datenbank core_test
Tests:   powershell -ExecutionPolicy Bypass -File tests\dienste\testplattform.ps1 test
Beenden: powershell -ExecutionPolicy Bypass -File tests\dienste\testplattform.ps1 stopp
'@
