
@echo off
setlocal EnableExtensions EnableDelayedExpansion

set "ROOT=C:\xampp\htdocs"
set "PHP=C:\xampp\php\php.exe"
set "LOGDIR=%ROOT%\test-results"

set /a PHP_PASS=0
set /a PHP_FAIL=0
set /a PHP_TOTAL=0
set /a NODE_PASS=0
set /a NODE_FAIL=0
set /a NODE_TOTAL=0
set /a LINT_PASS=0
set /a LINT_FAIL=0
set /a LINT_TOTAL=0

if not exist "%PHP%" (
  echo PHP NOT FOUND
  pause
  exit /b 1
)

if not exist "%ROOT%\akampack\tests" (
  echo TEST DIRECTORY NOT FOUND
  pause
  exit /b 1
)

if not exist "%LOGDIR%" mkdir "%LOGDIR%"

cd /d "%ROOT%"

type nul > "%LOGDIR%\lint-failures.txt"
type nul > "%LOGDIR%\php-failures.txt"
type nul > "%LOGDIR%\node-failures.txt"

echo ==========================================
echo PROJECT STATUS
echo ==========================================
git status -sb

echo.
echo ==========================================
echo PHP VERSION
echo ==========================================
"%PHP%" -v
"%PHP%" -m > "%LOGDIR%\php-modules.txt"

echo.
echo ==========================================
echo PHP SYNTAX CHECK
echo ==========================================

for /r "%ROOT%\akampack" %%F in (*.php) do (
  set /a LINT_TOTAL+=1
  "%PHP%" -l "%%F" > "%LOGDIR%\lint-!LINT_TOTAL!.log" 2>&1
  if errorlevel 1 (
    set /a LINT_FAIL+=1
    >> "%LOGDIR%\lint-failures.txt" echo FAIL: %%F
    type "%LOGDIR%\lint-!LINT_TOTAL!.log" >> "%LOGDIR%\lint-failures.txt"
  ) else (
    set /a LINT_PASS+=1
  )
)

echo.
echo ==========================================
echo PHP TESTS
echo ==========================================

for /r "%ROOT%\akampack" %%F in (*_test.php) do (
  set /a PHP_TOTAL+=1
  echo RUN: %%F
  "%PHP%" "%%F" > "%LOGDIR%\php-!PHP_TOTAL!.log" 2>&1
  if errorlevel 1 (
    set /a PHP_FAIL+=1
    >> "%LOGDIR%\php-failures.txt" echo FAIL: %%F
    type "%LOGDIR%\php-!PHP_TOTAL!.log" >> "%LOGDIR%\php-failures.txt"
  ) else (
    set /a PHP_PASS+=1
    echo PASS: %%F
  )
)

echo.
echo ==========================================
echo CENTRAL MODULE CONTRACT TEST
echo ==========================================

set /a PHP_TOTAL+=1
"%PHP%" "%ROOT%\akampack\tests\module_contract_smoke.php" > "%LOGDIR%\php-!PHP_TOTAL!.log" 2>&1

if errorlevel 1 (
  set /a PHP_FAIL+=1
  >> "%LOGDIR%\php-failures.txt" echo FAIL: module_contract_smoke.php
  type "%LOGDIR%\php-!PHP_TOTAL!.log" >> "%LOGDIR%\php-failures.txt"
) else (
  set /a PHP_PASS+=1
  echo PASS: module_contract_smoke.php
)

echo.
echo ==========================================
echo NODE TESTS
echo ==========================================

for %%F in (
  akampack\tests\article_editor_link_test.mjs
  akampack\tests\builder_interaction_test.mjs
  akampack\tests\menu_appearance_test.mjs
  akampack\tests\visual_preview_test.mjs
) do (
  if exist "%ROOT%\%%F" (
    set /a NODE_TOTAL+=1
    echo RUN: %%F
    node "%ROOT%\%%F" > "%LOGDIR%\node-!NODE_TOTAL!.log" 2>&1
    if errorlevel 1 (
      set /a NODE_FAIL+=1
      >> "%LOGDIR%\node-failures.txt" echo FAIL: %%F
      type "%LOGDIR%\node-!NODE_TOTAL!.log" >> "%LOGDIR%\node-failures.txt"
    ) else (
      set /a NODE_PASS+=1
      echo PASS: %%F
    )
  )
)

echo.
echo ==========================================
echo FINAL SUMMARY
echo ==========================================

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
) > "%LOGDIR%\summary.txt"

type "%LOGDIR%\summary.txt"

echo.
echo LOG DIRECTORY: %LOGDIR%
echo ==========================================
pause
