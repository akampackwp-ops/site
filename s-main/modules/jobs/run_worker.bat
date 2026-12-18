@echo off
cd /d "C:\xampp\htdocs\s\modules\jobs"

"C:\xampp\php\php.exe" "C:\xampp\htdocs\s\modules\jobs\worker.php" worker_test

echo.
echo Worker finished. Press any key to close this window.
pause > nul