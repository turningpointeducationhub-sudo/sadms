@echo off
rem Runs the SADMS Tally Agent in this window (close the window or press Ctrl+C to stop it).
setlocal
cd /d "%~dp0"
title SADMS Tally Agent
rem Node.js: the copy in this folder's "node" subfolder (the complete package has it), else one installed on this PC.
set "NODE_EXE=%~dp0node\node.exe"
if not exist "%NODE_EXE%" set "NODE_EXE=node"
"%NODE_EXE%" --version >nul 2>nul || goto nonode
"%NODE_EXE%" agent.mjs %*
if errorlevel 1 pause
exit /b
:nonode
echo Cannot start Node.js. This folder should contain node\node.exe: copy the complete SADMS-Tally-Agent folder
echo from the zip again, or install the LTS version of Node.js from https://nodejs.org. Needs 64-bit Windows 10 or 11.
pause
exit /b 1
