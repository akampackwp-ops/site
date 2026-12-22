
@echo off
setlocal EnableExtensions EnableDelayedExpansion

set "ROOT=C:\xampp\htdocs"
set "PHP=C:\xampp\php\php.exe"
set "LOGDIR=%ROOT%\test-results"
set /a PASS=0
set /a FAIL=0
set /a LINT_PASS=0
set /a LINT_FAIL=0

if not exist "%PHP%" (
  echo PHP NOT FOUND: %PHP%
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

echo ==========================================
echo PROJECT STATUS
echo ==========================================
git status -sb
git status --short > "%LOGDIR%\git-status.txt"
git remote -v > "%LOGDIR%\git-remote.txt"

echo.
echo ==========================================
echo PHP VERSION AND EXTENSIONS
echo ==========================================
"%PHP%" -v
"%PHP%" -m > "%LOGDIR%\php-modules.txt"

echo.
echo ==========================================
echo PHP SYNTAX CHECK
echo ==========================================
for /r "%ROOT%\akampack" %%F in (*.php) do (
  "%PHP%" -l "%%F" > "%LOGDIR%\lint-!LINT_PASS!-!LINT_FAIL!.txt" 2>&1
  if errorlevel 1 (
    set /a LINT_FAIL+=1
    echo FAIL: %%F
    type "%LOGDIR%\lint-!LINT_PASS!-!LINT_FAIL!.txt"
  ) else (
    set /a LINT_PASS+=1
  )
)

echo.
echo ==========================================
echo PHP TESTS
echo ==========================================
for /r "%ROOT%\akampack" %%F in (*_test.php) do (
  set /a TOTAL+=1
  echo RUN: %%F
  "%PHP%" "%%F" > "%LOGDIR%\php-!TOTAL!.log" 2>&1
  if errorlevel 1 (
    set /a FAIL+=1
    echo FAIL: %%F
    type "%LOGDIR%\php-!TOTAL!.log"
  ) else (
    set /a PASS+=1
    echo PASS: %%F
    type "%LOGDIR%\php-!TOTAL!.log"
  )
)

echo.
echo ==========================================
echo CENTRAL MODULE CONTRACT TEST
echo ==========================================
"%PHP%" "%ROOT%\akampack\tests\module_contract_smoke.php" > "%LOGDIR%\module-contract.log" 2>&1
if errorlevel 1 (
  set /a FAIL+=1
  echo FAIL: module_contract_smoke.php
  type "%LOGDIR%\module-contract.log"
) else (
  set /a PASS+=1
  echo PASS: module_contract_smoke.php
  type "%LOGDIR%\module-contract.log"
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
    set /a TOTAL_NODE+=1
    echo RUN: %%F
    node "%ROOT%\%%F" > "%LOGDIR%\node-!TOTAL_NODE!.log" 2>&1
    if errorlevel 1 (
      set /a NODE_FAIL+=1
      echo FAIL: %%F
      type "%LOGDIR%\node-!TOTAL_NODE!.log"
    ) else (
      set /a NODE_PASS+=1
      echo PASS: %%F
      type "%LOGDIR%\node-!TOTAL_NODE!.log"
    )
  )
)

echo.
echo ==========================================
echo FINAL SUMMARY
echo ==========================================
echo PHP TEST PASS: %PASS%
echo PHP TEST FAIL: %FAIL%
echo NODE TEST PASS: %NODE_PASS%
echo NODE TEST FAIL: %NODE_FAIL%
echo PHP LINT PASS: %LINT_PASS%
echo PHP LINT FAIL: %LINT_FAIL%
echo.
echo LOG DIRECTORY: %LOGDIR%
echo ==========================================

(
 echo PHP_TEST_PASS=%PASS%
 echo PHP_TEST_FAIL=%FAIL%
 echo NODE_TEST_PASS=%NODE_PASS%
 echo NODE_TEST_FAIL=%NODE_FAIL%
 echo PHP_LINT_PASS=%LINT_PASS%
 echo PHP_LINT_FAIL=%LINT_FAIL%
) > "%LOGDIR%\summary.txt"

pause
