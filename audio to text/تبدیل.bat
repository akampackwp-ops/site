@echo off
setlocal
chcp 65001 >nul
title Persian Voice To Text - Whisper large-v3
cd /d "%~dp0"

set "OUTDIR=%~dp0output"
if not exist "%OUTDIR%" mkdir "%OUTDIR%"

where python >nul 2>nul
if errorlevel 1 (
    echo ERROR: Python was not found in PATH.
    pause
    exit /b 1
)

where ffmpeg >nul 2>nul
if errorlevel 1 (
    echo ERROR: FFmpeg was not found in PATH.
    pause
    exit /b 1
)

python -m whisper --help >nul 2>nul
if errorlevel 1 (
    echo ERROR: OpenAI Whisper is not installed for this Python.
    pause
    exit /b 1
)

set "FOUND=0"
for %%F in (*.mp3 *.wav *.m4a *.mp4 *.flac *.ogg *.wma *.aac *.webm *.mpeg *.mpga) do (
    if exist "%%~fF" (
        set "FOUND=1"
        echo.
        echo ==========================================
        echo Transcribing: %%~nxF
        echo ==========================================
        python -m whisper "%%~fF" --model large-v3 --language fa --task transcribe --device cuda --output_format txt --output_dir "%OUTDIR%"
        if errorlevel 1 (
            echo FAILED: %%~nxF
        ) else (
            echo DONE: %%~nxF
        )
    )
)

if "%FOUND%"=="0" (
    echo No supported audio files found in this folder.
)

echo.
echo Finished. Text files are in the output folder.
pause
