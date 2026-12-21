# M9 load test runner (docs/m9-spec.md §4). Run from the repo root in PowerShell.
#   .\load\run.ps1 -Start                    # 8 API servers on 8010-8017 + Reverb on 8080 (8001 belongs to another app)
#   .\load\run.ps1 -Scenario A               # A, B, BNEG, C1, C2, D1, D2 (race + verify), E (sales), F (reports alone)
#   .\load\run.ps1 -Scenario EF              # E with reports running during it
#   .\load\run.ps1 -Check                    # load/check.sql (19 integrity checks)
#   .\load\run.ps1 -Stop                     # stop the servers started by -Start
# Prerequisites: `php artisan rms:load:seed --slug=load` (writes load/.tokens.json) and
# `php load/admin-token.php` from backend/ (writes load/.admin-token.json). Both files are git-ignored.
param([string]$Scenario, [switch]$Start, [switch]$Stop, [switch]$Check, [string]$Duration = '10m')
$ErrorActionPreference = 'Stop'
$load = $PSScriptRoot
$res = Join-Path $load 'results'; $logs = Join-Path $load 'logs'
New-Item -ItemType Directory -Force $res, $logs | Out-Null
$ports = 8010..8017

if ($Start) {
    Push-Location (Join-Path $load '..\backend')
    $ids = foreach ($p in $ports) { (Start-Process php -ArgumentList 'artisan', 'serve', '--host=127.0.0.1', "--port=$p" -WindowStyle Hidden -PassThru -RedirectStandardOutput "$logs\serve-$p.log" -RedirectStandardError "$logs\serve-$p.err").Id }
    $ids += (Start-Process php -ArgumentList 'artisan', 'reverb:start', '--host=127.0.0.1', '--port=8080' -WindowStyle Hidden -PassThru -RedirectStandardOutput "$logs\reverb.log" -RedirectStandardError "$logs\reverb.err").Id
    Pop-Location
    $ids -join ',' | Set-Content "$logs\pids.txt"
    Write-Host "Started: $($ids -join ', ')"
}

if ($Scenario) {
    $env:PORTS = ($ports -join ',')
    Push-Location $load
    try {
        if ($Scenario -in 'A', 'B', 'BNEG', 'C1', 'C2', 'D1', 'D2') {
            Remove-Item "results\$Scenario.log" -ErrorAction SilentlyContinue   # k6 appends to console output
            node verify.mjs before $Scenario
            $env:SCN = $Scenario
            k6 run -q --console-output "results\$Scenario.log" --summary-export "results\$Scenario-k6.json" race.js
            node verify.mjs check $Scenario
        } elseif ($Scenario -eq 'E') {
            k6 run --summary-export results\E-k6.json -e DURATION=$Duration pos.js
        } elseif ($Scenario -eq 'F') {
            k6 run --summary-export results\F-k6.json reports.js
        } elseif ($Scenario -eq 'EF') {
            k6 run --summary-export results\EF-k6.json -e DURATION=$Duration -e WITH_REPORTS=1 pos.js
        }
    } finally { Pop-Location }
}

if ($Check) { php (Join-Path $load 'sql.php') (Join-Path $load 'check.sql') }

if ($Stop) {
    $owners = Get-NetTCPConnection -State Listen -ErrorAction SilentlyContinue | Where-Object { $_.LocalPort -in ($ports + 8080) } | Select-Object -ExpandProperty OwningProcess -Unique
    $started = if (Test-Path "$logs\pids.txt") { (Get-Content "$logs\pids.txt") -split ',' } else { @() }
    foreach ($id in @($owners) + $started) { if ($id) { Stop-Process -Id $id -Force -ErrorAction SilentlyContinue } }
    Write-Host 'Stopped the load-test servers (ports 8010-8017, 8080).'
}
