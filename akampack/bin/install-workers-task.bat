@echo off
setlocal

set "SCRIPT=%~dp0install-workers-task.ps1"
set "PHP=C:\xampp\php\php.exe"
set "CMS=%~dp0.."

for %%I in ("%CMS%") do set "CMS=%%~fI"

if not exist "%SCRIPT%" (
    echo Worker installer was not found:
    echo %SCRIPT%
    pause
    exit /b 1
)

if not exist "%PHP%" (
    echo XAMPP PHP was not found at:
    echo %PHP%
    echo Edit the PhpPath value in install-workers-task.ps1 if XAMPP is installed elsewhere.
    pause
    exit /b 1
)

echo Installing Kaveh CMS background workers...
echo PHP: %PHP%
echo CMS: %CMS%
echo.

powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%SCRIPT%" -PhpPath "%PHP%" -CmsPath "%CMS%"
if errorlevel 1 (
    echo.
    echo Worker installation failed. Review the error above.
    pause
    exit /b 1
)

echo.
echo Worker tasks have been registered for the current Windows user.
echo They run automatically while that user is signed in.
echo.
pause
endlocal
