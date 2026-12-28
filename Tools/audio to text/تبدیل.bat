
@echo off
setlocal
chcp 65001 >nul
title Persian Voice To Text - Whisper large-v3
cd /d "%~dp0"

set "OUTDIR=%~dp0output"
if not exist "%OUTDIR%" mkdir "%OUTDIR%"

set "PYTHON=C:\Users\ali\AppData\Local\Programs\Python\Python310\python.exe"

if not exist "%PYTHON%" (
    echo Python not found!
    pause
    exit /b 1
)

where ffmpeg >nul 2>nul
if errorlevel 1 (
    echo ERROR: FFmpeg not found in PATH.
    pause
    exit /b 1
)

"%PYTHON%" -c "import whisper; print('Whisper OK')" 
if errorlevel 1 (
    echo ERROR: Whisper import failed.
    pause
    exit /b 1
)

set "FOUND=0"

for %%F in (*.mp3 *.wav *.m4a *.mp4 *.flac *.ogg *.wma *.aac *.webm *.mpeg *.mpga) do (
    if exist "%%~fF" (
        set "FOUND=1"
        echo.
        echo Processing: %%~nxF
        "%PYTHON%" -m whisper "%%~fF" --model large-v3 --language fa --task transcribe --device cuda --output_format txt --output_dir "%OUTDIR%"
        if errorlevel 1 (
            echo FAILED: %%~nxF
        ) else (
            echo DONE: %%~nxF
        )
    )
)

if "%FOUND%"=="0" echo No audio files found.

echo.
echo Finished. Check output folder.
pause
