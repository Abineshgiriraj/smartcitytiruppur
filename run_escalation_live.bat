@echo off
setlocal

cd /d "D:\xampp\htdocs\smartcitytiruppur" || exit /b 1

set "SMARTCITY_ENABLE_LIVE_ESCALATION=1"

echo [%date% %time%] Starting LIVE escalation >> D:\SmartCityLogs\escalation_cron.log

"D:\xampp\php\php.exe" pdf-escalate-complaints.php --live-execute --expect-db=smartcitytiruppur >> D:\SmartCityLogs\escalation_cron.log 2>&1

set "RESULT=%ERRORLEVEL%"

echo [%date% %time%] Finished with exit code %RESULT% >> D:\SmartCityLogs\escalation_cron.log

exit /b %RESULT%
