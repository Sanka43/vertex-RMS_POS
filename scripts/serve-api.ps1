$env:Path = [Environment]::GetEnvironmentVariable('Path', 'Machine') + ';' + [Environment]::GetEnvironmentVariable('Path', 'User')
Set-Location (Join-Path (Split-Path $PSScriptRoot -Parent) 'backend')
php artisan serve --host=127.0.0.1 --port=8000
