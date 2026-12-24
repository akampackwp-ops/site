@echo off
setlocal EnableExtensions EnableDelayedExpansion

rem Comprehensive AkamPack test runner.
rem Scope is akampack/ only. The separate s/ project is intentionally excluded.

for %%I in ("%~dp0.") do set "ROOT=%%~fI"
set "PHP=C:\xampp\php\php.exe"
set "LOGDIR=%ROOT%\test-results"

echo.
echo ============================================================
echo AkamPack comprehensive test runner
echo Root: %ROOT%
echo ============================================================

if not exist "%PHP%" (
  set "PHP_FOUND="
  for /f "delims=" %%P in ('where php 2^>nul') do if not defined PHP_FOUND set "PHP_FOUND=%%P"
  if defined PHP_FOUND set "PHP=!PHP_FOUND!"
)
if not exist "%PHP%" (
  echo ERROR: PHP CLI not found. Expected C:\xampp\php\php.exe or php in PATH.
  goto :fatal
)
if not exist "%ROOT%\akampack\tests\" (
  echo ERROR: AkamPack tests directory missing: %ROOT%\akampack\tests
  goto :fatal
)

set "NODE_AVAILABLE=0"
where node >nul 2>&1
if not errorlevel 1 set "NODE_AVAILABLE=1"

set "RUN_ID="
for /f %%I in ('powershell -NoProfile -Command "Get-Date -Format yyyyMMdd-HHmmss" 2^>nul') do set "RUN_ID=%%I"
if not defined RUN_ID set "RUN_ID=%DATE:/=-%-%TIME::=-%"
set "RUN_ID=%RUN_ID: =0%"
set "RUN_ID=%RUN_ID:.=-%"
set "RUN_ID=%RUN_ID:,=-%"
set "RUN_ID=%RUN_ID:/=-%"
set "RUN_ID=%RUN_ID:\=-%"
set "RUN_ID=%RUN_ID:;=-%"
set "RUN_ID=%RUN_ID:|=-%"
if not defined RUN_ID set "RUN_ID=fallback-%RANDOM%-%RANDOM%"

if not exist "%LOGDIR%" mkdir "%LOGDIR%" >nul 2>&1
set "RUN_DIR=%LOGDIR%\%RUN_ID%"
if exist "%RUN_DIR%" set "RUN_DIR=%LOGDIR%\%RUN_ID%-%RANDOM%"
mkdir "%RUN_DIR%" >nul 2>&1
if not exist "%RUN_DIR%\" (
  echo ERROR: Could not create result directory: %RUN_DIR%
  goto :fatal
)

set /a LINT_TOTAL=0,LINT_PASS=0,LINT_FAIL=0
set /a PHP_TOTAL=0,PHP_PASS=0,PHP_FAIL=0
set /a NODE_SYNTAX_TOTAL=0,NODE_SYNTAX_PASS=0,NODE_SYNTAX_FAIL=0
set /a NODE_TOTAL=0,NODE_PASS=0,NODE_FAIL=0
set "OVERALL_FAIL=0"

for %%F in (lint-failures.txt php-failures.txt node-failures.txt node-syntax-failures.txt php-results.txt node-results.txt node-syntax-results.txt all-tests.log all-tests.txt progress.txt) do type nul > "%RUN_DIR%\%%F"

> "%RUN_DIR%\environment.txt" echo AKAMPACK TEST RUN
>> "%RUN_DIR%\environment.txt" echo RUN_ID=%RUN_ID%
>> "%RUN_DIR%\environment.txt" echo ROOT=%ROOT%
>> "%RUN_DIR%\environment.txt" echo STARTED=%DATE% %TIME%
>> "%RUN_DIR%\environment.txt" echo PHP=%PHP%
>> "%RUN_DIR%\environment.txt" echo.
>> "%RUN_DIR%\environment.txt" echo GIT COMMIT:
git -C "%ROOT%" rev-parse HEAD >> "%RUN_DIR%\environment.txt" 2>&1
>> "%RUN_DIR%\environment.txt" echo.
>> "%RUN_DIR%\environment.txt" echo GIT STATUS:
git -C "%ROOT%" status -sb >> "%RUN_DIR%\environment.txt" 2>&1
>> "%RUN_DIR%\environment.txt" echo.
>> "%RUN_DIR%\environment.txt" echo PHP VERSION:
"%PHP%" -v >> "%RUN_DIR%\environment.txt" 2>&1
>> "%RUN_DIR%\environment.txt" echo.
>> "%RUN_DIR%\environment.txt" echo PHP MODULES:
"%PHP%" -m >> "%RUN_DIR%\environment.txt" 2>&1
>> "%RUN_DIR%\environment.txt" echo.
>> "%RUN_DIR%\environment.txt" echo NODE VERSION:
if "%NODE_AVAILABLE%"=="1" (node --version >> "%RUN_DIR%\environment.txt" 2>&1) else (>> "%RUN_DIR%\environment.txt" echo NODE_NOT_FOUND)
>> "%RUN_DIR%\environment.txt" echo.
>> "%RUN_DIR%\environment.txt" echo NPM VERSION:
if "%NODE_AVAILABLE%"=="1" (call npm --version >> "%RUN_DIR%\environment.txt" 2>&1) else (>> "%RUN_DIR%\environment.txt" echo NPM_NOT_FOUND)

> "%RUN_DIR%\progress.txt" echo STATUS=environment-recorded
>> "%RUN_DIR%\progress.txt" echo NEXT=php-lint
>> "%RUN_DIR%\progress.txt" echo STARTED=%DATE% %TIME%

echo.
echo [1/4] PHP syntax: scanning every PHP file under akampack...
>> "%RUN_DIR%\progress.txt" echo STATUS=php-lint-running
for /r "%ROOT%\akampack" %%F in (*.php) do call :run_php_lint "%%~fF"
>> "%RUN_DIR%\progress.txt" echo STATUS=php-lint-finished
>> "%RUN_DIR%\progress.txt" echo PHP_LINT_TOTAL=!LINT_TOTAL!
>> "%RUN_DIR%\progress.txt" echo PHP_LINT_FAIL=!LINT_FAIL!
echo PHP lint: !LINT_PASS! passed / !LINT_FAIL! failed / !LINT_TOTAL! files

echo.
echo [2/4] PHP tests: discovering every *_test.php under akampack...
>> "%RUN_DIR%\progress.txt" echo STATUS=php-tests-running
for /r "%ROOT%\akampack" %%F in (*_test.php) do call :run_php_test "%%~fF"
if exist "%ROOT%\akampack\tests\module_contract_smoke.php" call :run_php_test "%ROOT%\akampack\tests\module_contract_smoke.php"
>> "%RUN_DIR%\progress.txt" echo STATUS=php-tests-finished
>> "%RUN_DIR%\progress.txt" echo PHP_TEST_TOTAL=!PHP_TOTAL!
>> "%RUN_DIR%\progress.txt" echo PHP_TEST_FAIL=!PHP_FAIL!
echo PHP tests: !PHP_PASS! passed / !PHP_FAIL! failed / !PHP_TOTAL! files

echo.
echo [3/4] Node syntax: scanning every JS and MJS file under akampack...
>> "%RUN_DIR%\progress.txt" echo STATUS=node-syntax-running
if "%NODE_AVAILABLE%"=="1" (
  for /r "%ROOT%\akampack" %%F in (*.mjs) do call :run_node_syntax "%%~fF"
  for /r "%ROOT%\akampack" %%F in (*.js) do call :run_node_syntax "%%~fF"
  >> "%RUN_DIR%\progress.txt" echo STATUS=node-syntax-finished
  >> "%RUN_DIR%\progress.txt" echo NODE_SYNTAX_TOTAL=!NODE_SYNTAX_TOTAL!
  >> "%RUN_DIR%\progress.txt" echo NODE_SYNTAX_FAIL=!NODE_SYNTAX_FAIL!
  echo Node syntax: !NODE_SYNTAX_PASS! passed / !NODE_SYNTAX_FAIL! failed / !NODE_SYNTAX_TOTAL! files
) else (
  echo SKIPPED: Node.js is not installed.
  >> "%RUN_DIR%\node-syntax-failures.txt" echo SKIPPED: Node.js is not installed.
)

echo.
echo [4/4] Node tests: discovering MJS/JS tests under test folders...
>> "%RUN_DIR%\progress.txt" echo STATUS=node-tests-running
if "%NODE_AVAILABLE%"=="1" (
  for /r "%ROOT%\akampack" %%F in (*_test.mjs) do call :run_node_test "%%~fF"
  for /r "%ROOT%\akampack" %%F in (*.test.mjs) do call :run_node_test "%%~fF"
  for /r "%ROOT%\akampack" %%F in (*.spec.mjs) do call :run_node_test "%%~fF"
  for /r "%ROOT%\akampack" %%F in (*_test.js) do call :run_node_test "%%~fF"
  for /r "%ROOT%\akampack" %%F in (*.test.js) do call :run_node_test "%%~fF"
  for /r "%ROOT%\akampack" %%F in (*.spec.js) do call :run_node_test "%%~fF"
  echo Node tests: !NODE_PASS! passed / !NODE_FAIL! failed / !NODE_TOTAL! files
) else (
  echo SKIPPED: Node.js is not installed.
  >> "%RUN_DIR%\node-failures.txt" echo SKIPPED: Node.js is not installed.
)

if !LINT_TOTAL! EQU 0 set "OVERALL_FAIL=1"
if !PHP_TOTAL! EQU 0 set "OVERALL_FAIL=1"
if "%NODE_AVAILABLE%"=="1" if !NODE_SYNTAX_TOTAL! EQU 0 set "OVERALL_FAIL=1"
if "%NODE_AVAILABLE%"=="1" if !NODE_TOTAL! EQU 0 set "OVERALL_FAIL=1"
if !LINT_FAIL! GTR 0 set "OVERALL_FAIL=1"
if !PHP_FAIL! GTR 0 set "OVERALL_FAIL=1"
if !NODE_SYNTAX_FAIL! GTR 0 set "OVERALL_FAIL=1"
if !NODE_FAIL! GTR 0 set "OVERALL_FAIL=1"
if "%NODE_AVAILABLE%"=="0" set "OVERALL_FAIL=1"

>> "%RUN_DIR%\progress.txt" echo STATUS=all-tests-finished
>> "%RUN_DIR%\progress.txt" echo NODE_TEST_TOTAL=!NODE_TOTAL!
>> "%RUN_DIR%\progress.txt" echo NODE_TEST_FAIL=!NODE_FAIL!
>> "%RUN_DIR%\progress.txt" echo FINISHED=%DATE% %TIME%

(
  echo RUN_ID=%RUN_ID%
  echo PHP_LINT_TOTAL=!LINT_TOTAL!
  echo PHP_LINT_PASS=!LINT_PASS!
  echo PHP_LINT_FAIL=!LINT_FAIL!
  echo PHP_TEST_TOTAL=!PHP_TOTAL!
  echo PHP_TEST_PASS=!PHP_PASS!
  echo PHP_TEST_FAIL=!PHP_FAIL!
  echo NODE_SYNTAX_TOTAL=!NODE_SYNTAX_TOTAL!
  echo NODE_SYNTAX_PASS=!NODE_SYNTAX_PASS!
  echo NODE_SYNTAX_FAIL=!NODE_SYNTAX_FAIL!
  echo NODE_TEST_TOTAL=!NODE_TOTAL!
  echo NODE_TEST_PASS=!NODE_PASS!
  echo NODE_TEST_FAIL=!NODE_FAIL!
  echo NODE_AVAILABLE=%NODE_AVAILABLE%
  echo OVERALL_STATUS= !OVERALL_FAIL!
  echo RESULT_DIRECTORY=test-results\%RUN_ID%
) > "%RUN_DIR%\summary.txt"

(
  echo AKAMPACK AUTOMATED TEST REPORT
  echo RUN_ID=%RUN_ID%
  echo FINISHED=%DATE% %TIME%
  echo.
  type "%RUN_DIR%\summary.txt"
  echo.
  echo Test scope: PHP lint for all PHP files; all *_test.php plus module_contract_smoke.php; JS/MJS syntax; MJS/JS test files under test directories.
  echo Project scope: akampack/ only. The separate s/ project is excluded.
  echo.
  echo Manual acceptance tests are not falsely marked as automated passes:
  echo - MySQL/MariaDB transactions, crash recovery, migrations and concurrency on a real test database.
  echo - Browser E2E: page builder, editor, menus, footer, media picker, responsive layout, save/reload/publish.
  echo - Installed-site HTTP routing, PHP error logs, public pages, uploads and backup/restore.
  echo - Google OAuth and Analytics/Search Console with a controlled test account.
  echo - GitHub/ChatGPT order, delivery, retry, schema validation and import end-to-end.
  echo - External HTTP/DNS/cURL behavior and social publisher integration using mocks/local test servers.
  echo.
  echo Full logs and per-test output are in: %RUN_DIR%
) > "%RUN_DIR%\report.txt"

copy /y "%RUN_DIR%\all-tests.log" "%RUN_DIR%\all-tests.txt" >nul
for %%F in (summary.txt report.txt environment.txt progress.txt lint-failures.txt php-failures.txt php-results.txt node-failures.txt node-results.txt node-syntax-failures.txt node-syntax-results.txt all-tests.txt) do copy /y "%RUN_DIR%\%%F" "%LOGDIR%\%%F" >nul
copy /y "%RUN_DIR%\all-tests.log" "%LOGDIR%\all-tests.log" >nul

echo.
echo ============================================================
echo FINAL RESULT
type "%RUN_DIR%\summary.txt"
echo.
echo Detailed report: %RUN_DIR%\report.txt
echo All logs:        %RUN_DIR%
echo Latest copies:   %LOGDIR%
echo ============================================================

if "!OVERALL_FAIL!"=="1" exit /b 1
exit /b 0

:run_php_lint
set /a LINT_TOTAL+=1
set "FILE=%~1"
set "LOG=%RUN_DIR%\lint-!LINT_TOTAL!.log"
echo [LINT !LINT_TOTAL!] !FILE!
"%PHP%" -l "!FILE!" > "!LOG!" 2>&1
if errorlevel 1 (
  set /a LINT_FAIL+=1
  >> "%RUN_DIR%\lint-failures.txt" echo FAIL: !FILE!
  type "!LOG!" >> "%RUN_DIR%\lint-failures.txt"
  >> "%RUN_DIR%\all-tests.log" echo FAIL PHP LINT: !FILE!
  type "!LOG!" >> "%RUN_DIR%\all-tests.log"
  echo [LINT FAIL] !FILE!
) else (
  set /a LINT_PASS+=1
  >> "%RUN_DIR%\all-tests.log" echo PASS PHP LINT: !FILE!
)
exit /b 0

:run_php_test
set /a PHP_TOTAL+=1
set "FILE=%~1"
set "LOG=%RUN_DIR%\php-!PHP_TOTAL!.log"
echo [PHP !PHP_TOTAL!] !FILE!
"%PHP%" "!FILE!" > "!LOG!" 2>&1
if errorlevel 1 (
  set /a PHP_FAIL+=1
  >> "%RUN_DIR%\php-failures.txt" echo FAIL: !FILE!
  type "!LOG!" >> "%RUN_DIR%\php-failures.txt"
  >> "%RUN_DIR%\php-results.txt" echo FAIL: !FILE!
  >> "%RUN_DIR%\all-tests.log" echo FAIL PHP: !FILE!
  type "!LOG!" >> "%RUN_DIR%\all-tests.log"
  echo   FAIL
) else (
  set /a PHP_PASS+=1
  >> "%RUN_DIR%\php-results.txt" echo PASS: !FILE!
  >> "%RUN_DIR%\all-tests.log" echo PASS PHP: !FILE!
  type "!LOG!" >> "%RUN_DIR%\all-tests.log"
  type "!LOG!"
  echo   PASS
)
exit /b 0

:run_node_syntax
set /a NODE_SYNTAX_TOTAL+=1
set "FILE=%~1"
set "LOG=%RUN_DIR%\node-syntax-!NODE_SYNTAX_TOTAL!.log"
echo [NODE SYNTAX !NODE_SYNTAX_TOTAL!] !FILE!
node --input-type=module --check < "!FILE!" > "!LOG!" 2>&1
if errorlevel 1 (
  set /a NODE_SYNTAX_FAIL+=1
  >> "%RUN_DIR%\node-syntax-failures.txt" echo FAIL: !FILE!
  type "!LOG!" >> "%RUN_DIR%\node-syntax-failures.txt"
  >> "%RUN_DIR%\all-tests.log" echo FAIL NODE SYNTAX: !FILE!
  type "!LOG!" >> "%RUN_DIR%\all-tests.log"
  echo [NODE SYNTAX FAIL] !FILE!
) else (
  set /a NODE_SYNTAX_PASS+=1
  >> "%RUN_DIR%\node-syntax-results.txt" echo PASS: !FILE!
  >> "%RUN_DIR%\all-tests.log" echo PASS NODE SYNTAX: !FILE!
)
exit /b 0

:run_node_test
set /a NODE_TOTAL+=1
set "FILE=%~1"
set "LOG=%RUN_DIR%\node-!NODE_TOTAL!.log"
echo [NODE !NODE_TOTAL!] !FILE!
node "!FILE!" > "!LOG!" 2>&1
if errorlevel 1 (
  set /a NODE_FAIL+=1
  >> "%RUN_DIR%\node-failures.txt" echo FAIL: !FILE!
  type "!LOG!" >> "%RUN_DIR%\node-failures.txt"
  >> "%RUN_DIR%\node-results.txt" echo FAIL: !FILE!
  >> "%RUN_DIR%\all-tests.log" echo FAIL NODE: !FILE!
  type "!LOG!" >> "%RUN_DIR%\all-tests.log"
  echo   FAIL
) else (
  set /a NODE_PASS+=1
  >> "%RUN_DIR%\node-results.txt" echo PASS: !FILE!
  >> "%RUN_DIR%\all-tests.log" echo PASS NODE: !FILE!
  type "!LOG!" >> "%RUN_DIR%\all-tests.log"
  type "!LOG!"
  echo   PASS
)
exit /b 0

:fatal
echo.
echo TEST RUNNER STOPPED BEFORE TEST EXECUTION.
exit /b 2
