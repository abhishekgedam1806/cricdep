@echo off
cd /d "%~dp0"
title CricketDep - Mobile Cloud Link

echo ========================================================
echo         CricketDep Mobile Cloud Link Generator
echo ========================================================
echo.

:: 1. Ensure MySQL is running (prevent duplicate instance crash)
tasklist | find /I "mysqld.exe" >nul 2>&1
if %ERRORLEVEL% NEQ 0 (
    echo [..] Starting MySQL database in background...
    if exist "C:\xampp\mysql\bin\mysqld.exe" (
        start "" /B cmd /c "cd /d C:\xampp && mysql\bin\mysqld.exe --defaults-file=mysql\bin\my.ini --standalone"
        ping -n 3 127.0.0.1 >nul
    )
) else (
    echo [OK] MySQL already running.
)

:: 2. Ensure PHP server is running
netstat -ano | findstr 0.0.0.0:8000 >nul 2>&1
if %ERRORLEVEL% NEQ 0 (
    echo [..] Starting local PHP server on port 8000...
    if exist "C:\xampp\php\php.exe" set "PATH=C:\xampp\php;%PATH%"
    start "" /B php -S 0.0.0.0:8000 router.php
    ping -n 2 127.0.0.1 >nul
)

echo [OK] Local server is active.
echo [..] Starting secure Cloud Tunnel for Mobile...
echo.
echo ========================================================
echo   Copy the HTTPS Forwarding Link on your Mobile Phone!
echo   Keep this window open while using on mobile.
echo ========================================================
echo.

ngrok http 8000
pause

