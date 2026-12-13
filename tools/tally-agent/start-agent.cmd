@echo off
rem Runs the SADMS Tally Agent in this window (close the window or press Ctrl+C to stop it).
cd /d "%~dp0"
title SADMS Tally Agent
where node >nul 2>nul || (echo Node.js is not installed. Install the LTS version from https://nodejs.org and try again. & pause & exit /b 1)
node agent.mjs %*
if errorlevel 1 pause
