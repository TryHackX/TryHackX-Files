@echo off
rem TryHackX Files upload server launcher for Windows.
rem Creates the virtual environment on first use, updates its packages after an upgrade and
rem starts upload_server.py.

setlocal
if exist "%~dp0filehost-env.bat" call "%~dp0filehost-env.bat"
cd /d "%~dp0.."

if not exist "venv\Scripts\python.exe" (
    echo [TryHackX Files] Creating the Python environment...
    python -m venv venv || goto :error
)
fc /b requirements-lock.txt venv\requirements-lock.installed >nul 2>&1
if errorlevel 1 (
    echo [TryHackX Files] Installing the Python packages of this version...
    venv\Scripts\python -m pip install --disable-pip-version-check --require-hashes -r requirements-lock.txt || goto :error
    copy /y requirements-lock.txt venv\requirements-lock.installed >nul
)

echo [TryHackX Files] Starting the upload server on port 8001...
venv\Scripts\python upload_server.py
goto :eof

:error
echo [TryHackX Files] Python dependency installation failed. Verify that Python 3.11+ is installed.
pause
