@echo off
REM Lance le site en local sur http://localhost:8000
REM Cherche PHP dans WAMP (C:\wamp64 ou C:\wamp) puis dans XAMPP.
cd /d "%~dp0"
set "PHP="
for /d %%D in ("C:\wamp64\bin\php\php8*") do if exist "%%D\php.exe" set "PHP=%%D\php.exe"
if not defined PHP for /d %%D in ("C:\wamp\bin\php\php8*") do if exist "%%D\php.exe" set "PHP=%%D\php.exe"
if not defined PHP if exist "C:\xampp\php\php.exe" set "PHP=C:\xampp\php\php.exe"
if not defined PHP (
  echo PHP 8 introuvable. Verifie que WAMP est installe dans C:\wamp64
  pause
  exit /b
)
echo PHP utilise : %PHP%
"%PHP%" -r "if (PHP_VERSION_ID < 80100) { echo 'PHP trop ancien : il faut 8.1 ou plus'.PHP_EOL; exit(1);} foreach (['pdo_mysql','curl','mbstring'] as $x) if (!extension_loaded($x)) { echo 'Extension manquante : '.$x.' (a activer dans le php.ini de ce dossier)'.PHP_EOL; exit(1);} echo 'PHP '.PHP_VERSION.' OK'.PHP_EOL;"
if errorlevel 1 (
  pause
  exit /b
)
echo.
echo Site lance sur http://localhost:8000  (laisse cette fenetre ouverte)
start "" http://localhost:8000
"%PHP%" -S localhost:8000
