# Stops the SADMS Tally Agent and removes it from Windows start-up.
$dir = Split-Path -Parent $MyInvocation.MyCommand.Path
$link = Join-Path ([Environment]::GetFolderPath('Startup')) 'SADMS Tally Agent.lnk'
if (Test-Path $link) { Remove-Item $link; Write-Host 'Removed from Windows start-up.' }
$lock = Join-Path $dir 'state\agent.lock'
if (Test-Path $lock) {
  $agentPid = [int](Get-Content $lock)
  if (Get-Process -Id $agentPid -ErrorAction SilentlyContinue) { Stop-Process -Id $agentPid; Write-Host 'Stopped the running agent.' }
  Remove-Item $lock -ErrorAction SilentlyContinue
}
