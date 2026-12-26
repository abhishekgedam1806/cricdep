@echo off
cd /d "%~dp0"
title CricketDep Server

:: Add PHP from XAMPP if not in PATH
if exist "C:\xampp\php\php.exe" (
    set "PATH=C:\xampp\php;%PATH%"
)

:: 1. Ensure MySQL Database is running in background (prevent duplicate instance crash)
tasklist | find /I "mysqld.exe" >nul 2>&1
if %ERRORLEVEL% NEQ 0 (
    echo [..] Starting MySQL database in background...
    if exist "C:\xampp\mysql\bin\mysqld.exe" (
        start "" /B cmd /c "cd /d C:\xampp && mysql\bin\mysqld.exe --defaults-file=mysql\bin\my.ini --standalone"
        ping -n 3 127.0.0.1 >nul
    )
) else (
    echo [OK] MySQL Database already running.
)

echo ===================================================
echo     CricketDep Server is Running!
echo ===================================================
echo   URL:      http://localhost:8000
echo   Database: MySQL (Active on Port 3306)
echo   To Stop:  Close this window or press Ctrl+C
echo ===================================================
echo.

:: 2. Open default browser
start http://localhost:8000

:: 3. Start PHP development server
php -S 0.0.0.0:8000 router.php

echo.
pause
