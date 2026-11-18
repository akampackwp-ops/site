@echo off
setlocal
cd /d "%~dp0"
where py >nul 2>nul
if %errorlevel%==0 goto use_py
where python >nul 2>nul
if %errorlevel%==0 goto use_python
echo Python is not installed or not available in PATH.
echo Install Python or open this folder through an existing local web server.
pause
exit /b 1
:use_py
start "" http://127.0.0.1:8765/review.html
py -m http.server 8765 --bind 127.0.0.1
goto end
:use_python
start "" http://127.0.0.1:8765/review.html
python -m http.server 8765 --bind 127.0.0.1
:end
