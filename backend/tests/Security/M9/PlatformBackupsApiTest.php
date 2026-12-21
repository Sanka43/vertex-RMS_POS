<?php

use App\Core\Backup\BackupRecord;
use App\Core\Backup\RestoreRecord;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Feature/M8/PlatformSetup.php';

beforeEach(function () {
    platformSetup($this);
    $this->admin = ($this->operator)('admin@platform.test');
    $this->travelTo(now()->startOfSecond());
    $this->cafe = $this->newTenant('Backup Cafe');
    $this->backup = fn (?string $tenant, string $status, int $minutesAgo, string $copy = 'succeeded') => BackupRecord::query()->forceCreate([
        'tenant_id' => $tenant, 'kind' => 'scheduled', 'status' => $status, 'copy_status' => $copy,
        'started_at' => now()->subMinutes($minutesAgo), 'finished_at' => now()->subMinutes($minutesAgo),
        'failed_step' => $status === 'failed' ? 'dump_step_marker' : null,
    ] + ($status === 'succeeded' ? ['file_name' => 'secret-file-marker.rmsbak', 'size_bytes' => 2048, 'sha256' => str_repeat('a', 64)] : []));
    BackupRecord::query()->delete(); // creating the tenant may have recorded one
});

it('shows each database, its last good backup and the last drill', function () {
    ($this->backup)(null, 'succeeded', 10);
    ($this->backup)($this->cafe->id, 'succeeded', 400);
    ($this->backup)($this->cafe->id, 'failed', 5);
    RestoreRecord::query()->forceCreate(['kind' => 'drill', 'status' => 'succeeded', 'started_at' => now()->subHour(), 'finished_at' => now(),
        'operator' => 'operator-marker', 'checks' => ['database' => 'rms_drill_marker']]);

    $res = ($this->p)($this->admin, 'GET', '/backups')->assertOk();
    expect($res->json('data'))->toBe([
        'healthy' => false,
        'databases' => [
            ['tenant_id' => null, 'slug' => null, 'name' => 'Platform (control)', 'state' => 'ok', 'last_success_at' => now()->subMinutes(10)->toIso8601String(),
                'age_minutes' => 10, 'size_bytes' => 2048, 'copy_status' => 'succeeded'],
            ['tenant_id' => $this->cafe->id, 'slug' => $this->cafe->slug, 'name' => $this->cafe->name, 'state' => 'failed',
                'last_success_at' => now()->subMinutes(400)->toIso8601String(), 'age_minutes' => 400, 'size_bytes' => 2048, 'copy_status' => 'succeeded'],
        ],
        'last_drill' => ['date' => now()->toIso8601String(), 'status' => 'succeeded'],
    ]);

    // No database details, whatever the records hold.
    config(['rms.backup.path' => 'C:\\path-marker']);
    $body = ($this->p)($this->admin, 'GET', '/backups')->getContent();
    $row = $this->cafe->database()->firstOrFail();
    foreach (['marker', $row->database_name, $row->username_encrypted, (string) $row->host, (string) config('database.connections.control.database'), str_repeat('a', 64)] as $secret) {
        expect($secret)->not->toBe('')->and($body)->not->toContain($secret);
    }
});

it('is healthy only when every database is backed up and copied', function () {
    $healthy = fn () => ($this->p)($this->admin, 'GET', '/backups')->assertOk()->json('data');
    expect($healthy()['healthy'])->toBeFalse()->and($healthy()['databases'][0]['state'])->toBe('never')->and($healthy()['last_drill'])->toBeNull();

    ($this->backup)(null, 'succeeded', 10);
    $cafe = ($this->backup)($this->cafe->id, 'succeeded', 10);
    expect($healthy()['healthy'])->toBeTrue();
    $cafe->forceFill(['copy_status' => 'not_configured'])->save();
    expect($healthy()['healthy'])->toBeFalse();
});

it('needs a signed-in operator with platform.backups.view', function () {
    $support = ($this->operator)('support@platform.test', 'Platform Support');
    ($this->p)($support, 'GET', '/backups')->assertOk();

    $permission = DB::connection('control')->table('platform_permissions')->where('name', 'platform.backups.view')->value('id');
    DB::connection('control')->table('platform_role_permissions')->where('permission_id', $permission)->delete();
    ($this->p)($support, 'GET', '/backups')->assertStatus(403);
    ($this->p)('', 'GET', '/backups')->assertStatus(401);
});
