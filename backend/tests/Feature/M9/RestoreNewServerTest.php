<?php

use App\Core\Backup\RestoreRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/BackupSetup.php';

/** docs/m9-spec.md area 1, new-server recovery. The drill on a separate cluster is described in docs/backup-restore.md. */
beforeEach(function () {
    m8Setup($this);
    backupSetup($this);
});
afterEach(fn () => File::deleteDirectory($this->tmp));

it('rebuilds control and every tenant from the files alone', function () {
    $other = otherTenant($this);
    trade($this);
    trade($other);
    expect(($this->cmd)('rms:backup:run')[0])->toBe(0);
    $control = ($this->newest)(null);
    $expected = [($this->print)($this->tenant), ($this->print)($other->tenant)];
    $grants = ($this->grants)($this->tenant);
    $restoreControl = fn (string $database) => ($this->cmd)('rms:restore:control', ['file' => $control, '--database' => $database, '--private-key' => $this->keyFile]);

    [$exit, $out] = $restoreControl(config('database.connections.control.database'));
    expect($exit)->toBe(1)->and($out)->toContain('already has tables');

    // The server is lost: tenant databases and roles are gone, and control comes back under a new name.
    $this->dropTestTenants();
    DB::connection('provisioner')->unprepared('CREATE DATABASE rms_test_new_control TEMPLATE template0');
    [$exit, $out] = $restoreControl('rms_test_new_control');
    expect($exit)->toBe(0, $out)->and($out)->toContain('with 2 tenants');

    config(['database.connections.control.database' => 'rms_test_new_control']);
    DB::purge('control');
    $ports = fn () => DB::connection('control')->table('tenant_database_connections')->distinct()->pluck('port')->all();
    DB::connection('control')->table('tenant_database_connections')->update(['port' => 5999]); // the lost server
    $run = fn (array $extra = []) => ($this->cmd)('rms:restore:tenants', $extra + ['--from' => $this->folder, '--private-key' => $this->keyFile]);

    // Neither a forgotten option nor a wrong one may touch another server.
    [$exit, $out] = $run();
    expect($exit)->toBe(1)->and($out)->toContain('different database server');
    expect($run(['--db-port' => '5998'])[0])->toBe(1)->and($ports())->toBe([5999]);

    $server = config('database.connections.control');
    [$exit, $out] = $run(['--db-host' => $server['host'], '--db-port' => (string) $server['port']]);
    expect($exit)->toBe(0, $out)->and($ports())->toBe([(int) $server['port']])
        ->and(RestoreRecord::query()->whereNotNull('tenant_id')->where('status', 'succeeded')->count())->toBe(2);

    foreach ([$this, $other] as $i => $t) {
        $now = ($this->print)($t->tenant);
        $differs = array_keys(array_diff_assoc($now, $expected[$i]));
        expect(array_values(array_diff($differs, ['personal_access_tokens', 'idempotency_keys'])))->toBe([])
            ->and(array_keys($now))->toBe(array_keys($expected[$i]));
        $t->tokens = [];
        ($t->paid)([($t->teaLine)(1)]);
    }
    expect(($this->grants)($this->tenant))->toBe($grants);

    // Running it again changes nothing.
    disconnectTenant();
    $after = ($this->print)($this->tenant);
    [$exit, $out] = $run();
    expect($exit)->toBe(0, $out)->and($out)->toContain('already restored')->and(($this->print)($this->tenant))->toBe($after);
});
