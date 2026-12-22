@echo off
setlocal EnableExtensions EnableDelayedExpansion

rem Run the complete automatically executable AkamPack test suite.
rem This script intentionally excludes the separate s/ project and live DB/browser/API acceptance tests.

set "ROOT=%~dp0"
for %%I in ("%ROOT%.") do set "ROOT=%%~fI"
set "PHP=C:\xampp\php\php.exe"
set "LOGDIR=%ROOT%\test-results"

if not exist "%PHP%" (
  for /f "delims=" %%P in ('where php 2^>nul') do if not defined PHP_FOUND set "PHP_FOUND=%%P"
  if defined PHP_FOUND set "PHP=%PHP_FOUND%"
)
if not exist "%PHP%" (
  echo ERROR: PHP CLI was not found. Expected C:\xampp\php\php.exe or php in PATH.
  exit /b 2
)
if not exist "%ROOT%\akampack\tests" (
  echo ERROR: AkamPack test directory was not found: %ROOT%\akampack\tests
  exit /b 2
)

where node >nul 2>&1
if errorlevel 1 (set "NODE_AVAILABLE=0") else (set "NODE_AVAILABLE=1")

for /f %%I in ('powershell -NoProfile -Command "Get-Date -Format yyyyMMdd-HHmmss"') do set "RUN_ID=%%I"
if not defined RUN_ID (
  echo ERROR: Could not create a unique test run ID.
  exit /b 2
)

set "RUN_DIR=%LOGDIR%\%RUN_ID%"
if exist "%RUN_DIR%" set "RUN_DIR=%RUN_DIR%-%RANDOM%"
mkdir "%RUN_DIR%" >nul 2>&1
if not exist "%RUN_DIR%" (
  echo ERROR: Could not create log directory: %RUN_DIR%
  exit /b 2
)

set /a PHP_PASS=0,PHP_FAIL=0,PHP_TOTAL=0
set /a NODE_PASS=0,NODE_FAIL=0,NODE_TOTAL=0
set /a LINT_PASS=0,LINT_FAIL=0,LINT_TOTAL=0
set /a NODE_SYNTAX_PASS=0,NODE_SYNTAX_FAIL=0,NODE_SYNTAX_TOTAL=0

(
  echo AKAMPACK AUTOMATED TEST RUN
  echo RUN_ID=%RUN_ID%
  echo ROOT=%ROOT%
  echo STARTED=%DATE% %TIME%
  echo.
  echo GIT COMMIT:
  git -C "%ROOT%" rev-parse HEAD
  echo.
  echo GIT STATUS:
  git -C "%ROOT%" status -sb
  echo.
  echo PHP VERSION:
  "%PHP%" -v
  echo.
  echo PHP MODULES:
  "%PHP%" -m
  echo.
  echo NODE:
  if "%NODE_AVAILABLE%"=="1" (node --version) else (echo NODE_NOT_FOUND)
  echo.
  echo NPM:
  if "%NODE_AVAILABLE%"=="1" (npm --version) else (echo NPM_NOT_FOUND)
) > "%RUN_DIR%\environment.txt" 2>&1

type nul > "%RUN_DIR%\lint-failures.txt"
type nul > "%RUN_DIR%\php-failures.txt"
type nul > "%RUN_DIR%\node-failures.txt"
type nul > "%RUN_DIR%\node-syntax-failures.txt"
type nul > "%RUN_DIR%\php-results.txt"
type nul > "%RUN_DIR%\node-results.txt"
type nul > "%RUN_DIR%\node-syntax-results.txt"
type nul > "%RUN_DIR%\all-tests.log"

echo ================================================== 
echo AKAMPACK TEST RUN: %RUN_ID%
echo Logs: %RUN_DIR%
echo ==================================================

echo [1/5] PHP syntax check - all PHP files under akampack
for /r "%ROOT%\akampack" %%F in (*.php) do (
  set /a LINT_TOTAL+=1
  "%PHP%" -l "%%~fF" > "%RUN_DIR%\lint-!LINT_TOTAL!.log" 2>&1
  if errorlevel 1 (
    set /a LINT_FAIL+=1
    >> "%RUN_DIR%\lint-failures.txt" echo FAIL: %%~fF
    type "%RUN_DIR%\lint-!LINT_TOTAL!.log" >> "%RUN_DIR%\lint-failures.txt"
    >> "%RUN_DIR%\all-tests.log" echo FAIL PHP LINT: %%~fF
    type "%RUN_DIR%\lint-!LINT_TOTAL!.log" >> "%RUN_DIR%\all-tests.log"
  ) else (
    set /a LINT_PASS+=1
    >> "%RUN_DIR%\all-tests.log" echo PASS PHP LINT: %%~fF
  )
)
echo PHP_LINT_TOTAL=!LINT_TOTAL! PASS=!LINT_PASS! FAIL=!LINT_FAIL!

echo.
echo [2/5] PHP tests - auto-discover *_test.php
for /r "%ROOT%\akampack" %%F in (*_test.php) do call :run_php_test "%%~fF"
if exist "%ROOT%\akampack\tests\module_contract_smoke.php" call :run_php_test "%ROOT%\akampack\tests\module_contract_smoke.php"
echo PHP_TEST_TOTAL=!PHP_TOTAL! PASS=!PHP_PASS! FAIL=!PHP_FAIL!

echo.
echo [3/5] Node syntax check - all MJS files under akampack
if "%NODE_AVAILABLE%"=="1" (
  for /r "%ROOT%\akampack" %%F in (*.mjs) do (
    set /a NODE_SYNTAX_TOTAL+=1
    node --check "%%~fF" > "%RUN_DIR%\node-syntax-!NODE_SYNTAX_TOTAL!.log" 2>&1
    if errorlevel 1 (
      set /a NODE_SYNTAX_FAIL+=1
      >> "%RUN_DIR%\node-syntax-failures.txt" echo FAIL: %%~fF
      type "%RUN_DIR%\node-syntax-!NODE_SYNTAX_TOTAL!.log" >> "%RUN_DIR%\node-syntax-failures.txt"
      >> "%RUN_DIR%\all-tests.log" echo FAIL NODE SYNTAX: %%~fF
      type "%RUN_DIR%\node-syntax-!NODE_SYNTAX_TOTAL!.log" >> "%RUN_DIR%\all-tests.log"
    ) else (
      set /a NODE_SYNTAX_PASS+=1
      >> "%RUN_DIR%\all-tests.log" echo PASS NODE SYNTAX: %%~fF
    )
  )
  echo NODE_SYNTAX_TOTAL=!NODE_SYNTAX_TOTAL! PASS=!NODE_SYNTAX_PASS! FAIL=!NODE_SYNTAX_FAIL!
) else (
  echo SKIPPED: Node.js is not installed. See environment.txt.
  >> "%RUN_DIR%\node-syntax-failures.txt" echo SKIPPED: Node.js is not installed.
)

echo.
echo [4/5] Node tests - auto-discover *.mjs in akampack/tests
if "%NODE_AVAILABLE%"=="1" (
  for /r "%ROOT%\akampack\tests" %%F in (*.mjs) do call :run_node_test "%%~fF"
  echo NODE_TEST_TOTAL=!NODE_TOTAL! PASS=!NODE_PASS! FAIL=!NODE_FAIL!
) else (
  >> "%RUN_DIR%\node-failures.txt" echo SKIPPED: Node.js is not installed.
  echo NODE_TESTS_SKIPPED
)

echo.
echo [5/5] Final report
(
  echo PHP_TEST_TOTAL=!PHP_TOTAL!
  echo PHP_TEST_PASS=!PHP_PASS!
  echo PHP_TEST_FAIL=!PHP_FAIL!
  echo NODE_TEST_TOTAL=!NODE_TOTAL!
  echo NODE_TEST_PASS=!NODE_PASS!
  echo NODE_TEST_FAIL=!NODE_FAIL!
  echo PHP_LINT_TOTAL=!LINT_TOTAL!
  echo PHP_LINT_PASS=!LINT_PASS!
  echo PHP_LINT_FAIL=!LINT_FAIL!
  echo NODE_SYNTAX_TOTAL=!NODE_SYNTAX_TOTAL!
  echo NODE_SYNTAX_PASS=!NODE_SYNTAX_PASS!
  echo NODE_SYNTAX_FAIL=!NODE_SYNTAX_FAIL!
  echo NODE_AVAILABLE=!NODE_AVAILABLE!
  echo RUN_ID=!RUN_ID!
  echo RUN_DIRECTORY=test-results\!RUN_ID!
) > "%RUN_DIR%\summary.txt"

(
  echo AKAMPACK AUTOMATED TEST SUMMARY
  echo RUN_ID=!RUN_ID!
  echo.
  type "%RUN_DIR%\summary.txt"
  echo.
  echo Detailed logs: %RUN_DIR%
  echo Live database, browser, HTTP and external-service acceptance tests are NOT run by this script.
) > "%RUN_DIR%\report.txt"

copy /y "%RUN_DIR%\summary.txt" "%LOGDIR%\summary.txt" >nul
copy /y "%RUN_DIR%\lint-failures.txt" "%LOGDIR%\lint-failures.txt" >nul
copy /y "%RUN_DIR%\php-failures.txt" "%LOGDIR%\php-failures.txt" >nul
copy /y "%RUN_DIR%\node-failures.txt" "%LOGDIR%\node-failures.txt" >nul
copy /y "%RUN_DIR%\node-syntax-failures.txt" "%LOGDIR%\node-syntax-failures.txt" >nul
copy /y "%RUN_DIR%\environment.txt" "%LOGDIR%\environment.txt" >nul
copy /y "%RUN_DIR%\report.txt" "%LOGDIR%\report.txt" >nul
copy /y "%RUN_DIR%\all-tests.log" "%LOGDIR%\all-tests.log" >nul

type "%RUN_DIR%\report.txt"
echo.
echo Every individual log is saved in: %RUN_DIR%
echo Latest summary and failure lists are also copied to: %LOGDIR%

if !PHP_FAIL! GTR 0 exit /b 1
if !LINT_FAIL! GTR 0 exit /b 1
if !NODE_FAIL! GTR 0 exit /b 1
if !NODE_SYNTAX_FAIL! GTR 0 exit /b 1
exit /b 0

:run_php_test
set /a PHP_TOTAL+=1
set "TEST_FILE=%~1"
set "TEST_LOG=%RUN_DIR%\php-!PHP_TOTAL!.log"
echo RUN PHP: !TEST_FILE!
"%PHP%" "!TEST_FILE!" > "!TEST_LOG!" 2>&1
if errorlevel 1 (
  set /a PHP_FAIL+=1
  >> "%RUN_DIR%\php-failures.txt" echo FAIL: !TEST_FILE!
  type "!TEST_LOG!" >> "%RUN_DIR%\php-failures.txt"
  >> "%RUN_DIR%\php-results.txt" echo FAIL: !TEST_FILE!
  >> "%RUN_DIR%\all-tests.log" echo FAIL PHP: !TEST_FILE!
  type "!TEST_LOG!" >> "%RUN_DIR%\all-tests.log"
) else (
  set /a PHP_PASS+=1
  >> "%RUN_DIR%\php-results.txt" echo PASS: !TEST_FILE!
  >> "%RUN_DIR%\all-tests.log" echo PASS PHP: !TEST_FILE!
)
exit /b 0

:run_node_test
set /a NODE_TOTAL+=1
set "TEST_FILE=%~1"
set "TEST_LOG=%RUN_DIR%\node-!NODE_TOTAL!.log"
echo RUN NODE: !TEST_FILE!
node "!TEST_FILE!" > "!TEST_LOG!" 2>&1
if errorlevel 1 (
  set /a NODE_FAIL+=1
  >> "%RUN_DIR%\node-failures.txt" echo FAIL: !TEST_FILE!
  type "!TEST_LOG!" >> "%RUN_DIR%\node-failures.txt"
  >> "%RUN_DIR%\node-results.txt" echo FAIL: !TEST_FILE!
  >> "%RUN_DIR%\all-tests.log" echo FAIL NODE: !TEST_FILE!
  type "!TEST_LOG!" >> "%RUN_DIR%\all-tests.log"
) else (
  set /a NODE_PASS+=1
  >> "%RUN_DIR%\node-results.txt" echo PASS: !TEST_FILE!
  >> "%RUN_DIR%\all-tests.log" echo PASS NODE: !TEST_FILE!
)
exit /b 0
