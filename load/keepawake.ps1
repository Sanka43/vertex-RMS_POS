# Keeps Windows from sleeping while a load measurement runs (standby paused an earlier run). Ends after -Minutes.
param([int]$Minutes = 20)
Add-Type -Namespace W -Name P -MemberDefinition '[DllImport("kernel32.dll")] public static extern uint SetThreadExecutionState(uint f);'
$end = (Get-Date).AddMinutes($Minutes)
while ((Get-Date) -lt $end) { [W.P]::SetThreadExecutionState(0x80000003) | Out-Null; Start-Sleep 30 }
[W.P]::SetThreadExecutionState(0x80000000) | Out-Null
