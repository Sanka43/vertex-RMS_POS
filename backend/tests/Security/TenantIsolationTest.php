<?php

use App\Core\Tenant\TenantManager;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->a = $this->newTenant('Tenant A');
    $this->b = $this->newTenant('Tenant B');
});

/** Open a raw connection using one tenant's credentials against any database. */
function connectAs($tenant, string $database): PDO
{
    $c = $tenant->database;

    return new PDO("pgsql:host={$c->host};port={$c->port};dbname={$database}", $c->username_encrypted, $c->password_encrypted, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

it('keeps each tenant\'s rows to itself', function () {
    $tenants = app(TenantManager::class);
    $tenants->run($this->a, fn () => DB::connection('tenant')->table('system_settings')->insert(['setting_key' => 'secret', 'setting_value' => '"a"']));

    $seenByB = $tenants->run($this->b, fn () => DB::connection('tenant')->table('system_settings')->count());

    expect($seenByB)->toBe(0);
});

it('refuses one tenant\'s credentials on another tenant\'s database', function () {
    expect(fn () => connectAs($this->a, $this->b->database->database_name))->toThrow(PDOException::class);
});

it('refuses tenant credentials on the control database', function () {
    expect(fn () => connectAs($this->a, config('database.connections.control.database')))->toThrow(PDOException::class);
});

it('does not let the runtime role change the schema', function () {
    $pdo = connectAs($this->a, $this->a->database->database_name);

    expect(fn () => $pdo->exec('CREATE TABLE intruder (id int)'))->toThrow(PDOException::class)
        ->and(fn () => $pdo->exec('DROP TABLE system_settings'))->toThrow(PDOException::class);
});

it('has no tenant connection outside a tenant context', function () {
    expect(fn () => DB::connection('tenant')->select('select 1'))->toThrow(Exception::class);
});
