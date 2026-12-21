<?php
// Runs a SQL file (or -e "statement") against the `load` tenant DB through the app's tenant connection,
// so no psql or password is needed. Prints rows as tab-separated text; exit 1 if any row has bad > 0.
// Usage (from repo root): php load/sql.php load/check.sql   |   php load/sql.php -e "select 1"
require __DIR__.'/../backend/vendor/autoload.php';
$app = require __DIR__.'/../backend/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$sql = ($argv[1] ?? '') === '-e' ? $argv[2] : file_get_contents($argv[1]);
$tenant = App\Core\Tenant\Tenant::query()->where('slug', 'load')->firstOrFail();
$rows = app(App\Core\Tenant\TenantManager::class)->run($tenant, fn () => DB::connection('tenant')->select($sql));
$bad = 0;
foreach ($rows as $i => $r) {
    $r = (array) $r;
    if ($i === 0) echo implode("\t", array_keys($r)), "\n";
    echo implode("\t", array_map(fn ($v) => $v ?? 'NULL', $r)), "\n";
    if (isset($r['bad']) && is_numeric($r['bad']) && $r['bad'] > 0 && !str_starts_with((string) ($r['check_name'] ?? ''), 'summary')) $bad++;
}
fwrite(STDERR, count($rows)." row(s), {$bad} failing\n");
exit($bad > 0 ? 1 : 0);
