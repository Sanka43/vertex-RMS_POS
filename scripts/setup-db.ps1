# Creates the rms_admin role, the control database and the test database. Asks for the postgres superuser password.
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent

$line = Get-Content (Join-Path $root 'backend\.env') | Where-Object { $_ -match '^DB_PASSWORD=.+' } | Select-Object -First 1
if (-not $line) { throw 'Set DB_PASSWORD in backend\.env first.' }
$password = $line.Substring('DB_PASSWORD='.Length).Trim('"')

$psql = Get-ChildItem 'C:\Program Files\PostgreSQL\*\bin\psql.exe' | Sort-Object FullName | Select-Object -Last 1
if (-not $psql) { throw 'PostgreSQL is not installed.' }

& $psql.FullName -h 127.0.0.1 -U postgres -d postgres -v ON_ERROR_STOP=1 -v "pw=$password" -f (Join-Path $PSScriptRoot 'setup-db.sql') -f (Join-Path $PSScriptRoot 'setup-db-test.sql')
if ($LASTEXITCODE -ne 0) { throw 'Database setup failed.' }
Write-Host 'Database setup complete.'
