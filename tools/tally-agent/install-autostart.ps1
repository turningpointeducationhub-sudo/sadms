# Starts the SADMS Tally Agent automatically whenever you sign in to Windows (no window), and starts it now.
# No administrator rights needed: it only adds a shortcut to YOUR Startup folder.
$ErrorActionPreference = 'Stop'
$dir = Split-Path -Parent $MyInvocation.MyCommand.Path
# Node.js: the copy in this folder's "node" subfolder (the complete package has it), else one installed on this PC.
$node = Join-Path $dir 'node\node.exe'
if (-not (Test-Path -LiteralPath $node)) { $node = (Get-Command node -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1).Path }
if (-not $node) { throw 'Node.js was not found. This folder should contain node\node.exe: copy the complete SADMS-Tally-Agent folder from the zip again, or install the LTS version of Node.js from https://nodejs.org.' }
try { $nodeVersion = & $node --version } catch { $nodeVersion = $null }
if (-not $nodeVersion) { throw "Node.js could not be started ($node). The agent needs 64-bit Windows 10 or 11." }
if (-not (Test-Path (Join-Path $dir 'config.json'))) { throw 'config.json is missing. Copy config.example.json to config.json and paste your agent token first.' }
$vbs = Join-Path $dir 'run-hidden.vbs'
$link = Join-Path ([Environment]::GetFolderPath('Startup')) 'SADMS Tally Agent.lnk'
$shell = New-Object -ComObject WScript.Shell
$shortcut = $shell.CreateShortcut($link)
$shortcut.TargetPath = Join-Path $env:WINDIR 'System32\wscript.exe'
$shortcut.Arguments = '"' + $vbs + '"'
$shortcut.WorkingDirectory = $dir
$shortcut.Description = 'SADMS Tally Agent'
$shortcut.Save()
Start-Process -FilePath (Join-Path $env:WINDIR 'System32\wscript.exe') -ArgumentList ('"' + $vbs + '"') -WorkingDirectory $dir
Write-Host "Installed. The agent is running now (Node.js $nodeVersion) and will start each time you sign in to Windows."
Write-Host "Its log is in $(Join-Path $dir 'logs')."
