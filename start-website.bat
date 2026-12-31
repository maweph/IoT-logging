@echo off
rem Starts the IoT-logging website on this PC and opens it in the browser.
rem Close this window to stop it.
setlocal EnableExtensions DisableDelayedExpansion
title IoT-logging
set "PORT=8000"
set "URL=http://127.0.0.1:%PORT%/"
set "PHP="
cd /d "%~dp0"

rem --- Find PHP: next to this file, C:\php, XAMPP, winget, then PATH
call :try "%~dp0php\php.exe"
call :try "C:\php\php.exe"
call :try "C:\xampp\php\php.exe"
set "WINGET=%LOCALAPPDATA%\Microsoft\WinGet\Packages"
for /f "delims=" %%D in ('dir /b /ad /o-n "%WINGET%\PHP.PHP.*" 2^>nul') do call :try "%WINGET%\%%D\php.exe"
for %%P in (php.exe) do call :try "%%~$PATH:P"
if not defined PHP goto no_php

if not exist "public\index.php" goto no_site
if not exist "iot-logging-config.php" goto no_config

"%PHP%" -n -r "exit(PHP_VERSION_ID < 70400 ? 3 : 0);" >nul 2>&1
if %ERRORLEVEL% EQU 3 goto old_php
if %ERRORLEVEL% NEQ 0 goto broken_php

rem --- The site needs PHP's cURL extension. A fresh PHP has it, but switched off.
set "EXT="
"%PHP%" -r "exit(extension_loaded('curl') ? 0 : 1);" >nul 2>&1
if %ERRORLEVEL% EQU 0 goto start
for %%F in ("%PHP%") do set "EXT=%%~dpFext"
"%PHP%" -d "extension_dir='%EXT%'" -d extension=curl -r "exit(extension_loaded('curl') ? 0 : 1);" >nul 2>&1
if %ERRORLEVEL% NEQ 0 goto no_curl

:start
"%PHP%" -n -r "exit(@fsockopen('127.0.0.1', %PORT%, $e, $m, 0.5) ? 0 : 1);" >nul 2>&1
if %ERRORLEVEL% EQU 0 goto in_use

echo.
echo   IoT-logging is running at %URL%
echo   Keep this window open. Close it to stop the website.
echo.
rem Opens the browser after about two seconds, when the server is ready.
if not defined IOT_NO_BROWSER start "" /b cmd /c "ping -n 3 127.0.0.1 >nul & start %URL%"
if defined EXT goto start_with_curl
"%PHP%" -S 127.0.0.1:%PORT% -t public
goto stopped
:start_with_curl
"%PHP%" -d "extension_dir='%EXT%'" -d extension=curl -S 127.0.0.1:%PORT% -t public
:stopped
echo.
echo   The website has stopped.
goto end

:in_use
echo.
echo   Port %PORT% is already in use, so the website is probably running already.
echo   Opening %URL%
echo   If you see something else there, change PORT at the top of start-website.bat.
if not defined IOT_NO_BROWSER start %URL%
goto end

:no_php
echo.
echo   PHP was not found. To install it, open the Terminal app and run:
echo.
echo       winget install PHP.PHP.8.5
echo.
echo   Then double-click start-website.bat again.
goto end

:broken_php
echo.
echo   PHP was found but does not start:
echo   "%PHP%"
echo.
echo   Usually the Microsoft Visual C++ runtime is missing or too old.
echo   Open the Terminal app and run:
echo.
echo       winget install Microsoft.VCRedist.2015+.x64
goto end

:old_php
echo.
echo   This PHP is too old, the website needs version 7.4 or newer:
echo   "%PHP%"
goto end

:no_curl
echo.
echo   PHP's cURL extension could not be loaded. Expected it here:
echo   "%EXT%\php_curl.dll"
goto end

:no_config
echo.
echo   The file iot-logging-config.php is missing. Put it in this folder:
echo   "%~dp0"
if exist "iot-logging-config.php.txt" echo   Yours is called iot-logging-config.php.txt, remove the .txt at the end.
goto end

:no_site
echo.
echo   The folder "public" is missing. If you downloaded a ZIP file, extract all of it first.
goto end

:end
echo.
if not defined IOT_NO_BROWSER pause
exit /b

:try
if defined PHP exit /b
if "%~1"=="" exit /b
if exist "%~1" set "PHP=%~1"
exit /b
