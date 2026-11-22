@echo off
rem Checks config.json, TallyPrime and the SADMS token. Sends nothing to Tally.
cd /d "%~dp0"
where node >nul 2>nul || (echo Node.js is not installed. Install the LTS version from https://nodejs.org and try again. & pause & exit /b 1)
node agent.mjs --check
pause
