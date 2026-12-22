@echo off
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\export-local-database.ps1" %*
set "RESULT=%ERRORLEVEL%"
echo.
pause
exit /b %RESULT%
