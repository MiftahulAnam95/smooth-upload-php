@echo off
cd /d "%~dp0"
where php >nul 2>&1
if errorlevel 1 if exist C:\xampp\php\php.exe set "PATH=C:\xampp\php;%PATH%"
php check-excel.php
if errorlevel 1 (
 echo XLSX belum siap. Jalankan install-windows.bat terlebih dahulu.
 pause
 exit /b 1
)
echo Buka http://127.0.0.1:8000
php -d upload_max_filesize=100M -d post_max_size=110M -d memory_limit=512M -d max_execution_time=600 -S 127.0.0.1:8000 -t public
pause
