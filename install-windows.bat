@echo off
setlocal
cd /d "%~dp0"
where php >nul 2>&1
if errorlevel 1 if exist C:\xampp\php\php.exe set "PATH=C:\xampp\php;%PATH%"
where php >nul 2>&1
if errorlevel 1 goto nophp
where composer >nul 2>&1
if errorlevel 1 goto nocomposer
php -v
call composer install --no-dev --prefer-dist --optimize-autoloader
if errorlevel 1 goto failed
call composer check-platform-reqs --no-dev
if errorlevel 1 goto failed
php check-excel.php
if errorlevel 1 goto failed
echo Instalasi berhasil. Jalankan start-windows.bat.
pause
exit /b 0
:nophp
echo PHP tidak ditemukan. Install PHP 8.2+ atau XAMPP dan tambahkan ke PATH.
goto failed
:nocomposer
echo Install Composer dari https://getcomposer.org/download/ lalu buka ulang installer.
:failed
echo Instalasi belum berhasil. Periksa pesan error di atas dan README.md.
pause
exit /b 1
