@echo off
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0Install-MoeVibe.ps1"
set "moevibe_exit=%errorlevel%"
pause
exit /b %moevibe_exit%
