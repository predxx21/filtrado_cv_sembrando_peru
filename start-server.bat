@echo off
setlocal

cd /d "%~dp0"

set "PHP_EXE=php"
if exist "C:\xampp\php\php.exe" set "PHP_EXE=C:\xampp\php\php.exe"

echo Iniciando Filtro avanzado de CV...
echo URL: http://127.0.0.1:8000
echo.
"%PHP_EXE%" -S 127.0.0.1:8000 -t "%~dp0"

echo.
echo Servidor detenido.
pause
