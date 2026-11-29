@echo off
REM ------------------------------------------------------------------
REM  Démarre l'API Gestion de stage sur http://127.0.0.1:8000
REM
REM  Pourquoi ce script plutôt que "php artisan serve" ?
REM  PHP 8.5 affiche des avertissements "Deprecated" venant de Laravel
REM  12.25 (vendor). Avec display_errors=STDOUT, ils se glissent dans les
REM  réponses JSON et cassent le front. Ici on les masque (E_DEPRECATED)
REM  et on envoie les éventuelles erreurs vers la console (stderr).
REM  -> À supprimer après "composer update laravel/framework".
REM ------------------------------------------------------------------
cd /d "%~dp0"
docker compose up -d --wait
if errorlevel 1 (echo [ERREUR] Docker Desktop est-il lance ? & pause & exit /b 1)
set PHP=C:\php85\php.exe
echo API disponible sur http://127.0.0.1:8000  (Ctrl+C pour arreter)
REM Le serveur interne de PHP doit tourner depuis le dossier public
cd public
"%PHP%" -d error_reporting=24575 -d display_errors=stderr -S 127.0.0.1:8000 ..\vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php
