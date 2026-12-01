@echo off
cd /d "%~dp0"
rem Use PHP from PATH, or the one that comes with XAMPP
set "PHP=php"
where php >nul 2>nul
if errorlevel 1 (
  if exist "C:\xampp\php\php.exe" (
    set "PHP=C:\xampp\php\php.exe"
  ) else (
    echo PHP was not found. Install PHP 8.1+ or XAMPP.
    pause
    exit /b 1
  )
)
"%PHP%" -r "exit(extension_loaded('pdo_sqlite') ? 0 : 1);"
if errorlevel 1 (
  echo PHP PDO_SQLITE extension is missing. Enable extension=pdo_sqlite in php.ini.
  pause
  exit /b 1
)
echo Rayan's Grocery is running at http://127.0.0.1:8080  -  keep this window open.
start "" http://127.0.0.1:8080
rem router.php blocks direct download of the database and backups
"%PHP%" -S 127.0.0.1:8080 router.php
pause
