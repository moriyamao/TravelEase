@echo off
REM Starts TravelEase at http://localhost:8000 (start MySQL in XAMPP first).
cd /d "%~dp0"
where php >nul 2>nul
if errorlevel 1 (set "PHP=C:\xampp\php\php.exe") else (set "PHP=php")
if not exist ".env" echo No .env file found. Copy .env.example to .env and fill in the database settings first. & pause & exit /b 1
start "" http://localhost:8000/public/index.php
"%PHP%" -S localhost:8000
pause
