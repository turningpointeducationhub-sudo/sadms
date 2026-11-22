# Starts the SADMS Tally Agent automatically whenever you sign in to Windows (no window), and starts it now.
# No administrator rights needed: it only adds a shortcut to YOUR Startup folder.
$ErrorActionPreference = 'Stop'
$dir = Split-Path -Parent $MyInvocation.MyCommand.Path
if (-not (Get-Command node -ErrorAction SilentlyContinue)) { throw 'Node.js is not installed. Install the LTS version from https://nodejs.org first.' }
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
Write-Host "Installed. The agent is running now and will start each time you sign in to Windows."
Write-Host "Its log is in $(Join-Path $dir 'logs')."
