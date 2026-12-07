@echo off
rem Testplattform für Windows: ruft testplattform.ps1 auf (auch per Doppelklick). Einzelheiten dort und in docs/TESTEN.md.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0testplattform.ps1" %*
set code=%ERRORLEVEL%
if "%~1"=="" pause
exit /b %code%
