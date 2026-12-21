<?php

use App\Core\Backup\BackupFailed;
use App\Core\Backup\BackupRecord;
use App\Core\Backup\BackupService;
use App\Core\Backup\Keys;
use App\Core\Backup\RestoreRecord;
use App\Core\Backup\RestoreService;
use App\Core\Tenant\TenantStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/BackupSetup.php';

/** docs/m9-spec.md "Real restore tests". */
beforeEach(function () {
    m8Setup($this);
    backupSetup($this);
    $this->restore = fn (string $file, array $extra = []) => ($this->cmd)('rms:restore:tenant',
        $extra + ['slug' => $this->tenant->slug, 'file' => $file, '--private-key' => $this->keyFile]);
    $this->suspend = fn () => $this->tenant->refresh()->transitionTo(TenantStatus::Suspended, 'restore');
});
afterEach(fn () => File::deleteDirectory($this->tmp));

it('restores one tenant to its backup and leaves the other tenant untouched', function () {
    $other = otherTenant($this);
    trade($this);
    trade($other);
    $gone = ($this->req)('cashier', 'POST', '/customers', ['first_name' => 'Kamal', 'phone' => '0777654321'])->assertCreated()->json('data.id');

    [$exit, $out] = ($this->cmd)('rms:backup:run');
    expect($exit)->toBe(0, $out);
    $file = ($this->newest)($this->tenant);
    $atBackup = ($this->print)($this->tenant);
    $grants = ($this->grants)($this->tenant);
    $oldDatabase = ($this->pointer)($this->tenant)['database_name'];

    // Both tenants carry on trading after the backup, and one customer of A asks to be forgotten.
    ($this->paid)([($this->teaLine)(2)]);
    ($other->paid)([($other->teaLine)(5)]);
    ($this->req)('owner', 'POST', "/customers/{$gone}/anonymise", ['reason' => 'Asked'])->assertOk();
    expect(($this->print)($this->tenant)['payments'])->not->toBe($atBackup['payments']);
    $b = fn () => ['data' => ($this->print)($other->tenant), 'pointer' => ($this->pointer)($other->tenant),
        'grants' => ($this->grants)($other->tenant), 'role' => ($this->role)($other->tenant)];
    $bBefore = $b();

    ($this->suspend)();
    [$exit, $out] = ($this->restore)($file);
    expect($exit)->toBe(0, $out);

    // B first: nothing about it may have changed, its open session still works and its users can sign in.
    expect($b())->toBe($bBefore);
    ($other->req)('manager', 'GET', '/customers')->assertOk();
    $this->json('POST', '/api/v1/auth/login', ['email' => "owner@{$other->tenant->slug}.test", 'password' => $this->pw], ['X-Tenant' => $other->tenant->slug])->assertOk();

    // A equals the backup, apart from sessions, stored replies and the repeated anonymisation.
    $now = ($this->print)($this->tenant);
    $differs = array_keys(array_diff_assoc($now, $atBackup));
    expect(array_values(array_diff($differs, ['personal_access_tokens', 'idempotency_keys', 'customers'])))->toBe([])
        ->and(array_keys($now))->toBe(array_keys($atBackup))
        ->and($now['personal_access_tokens'])->toBe('0:')->and($now['idempotency_keys'])->toBe('0:')
        ->and(($this->grants)($this->tenant))->toBe($grants);
    $customers = ($this->asAdmin)($this->tenant, fn ($db) => $db->table('customers')->pluck('phone', 'id')->all());
    expect($customers)->toHaveCount(2)->and($customers[$gone])->toBeNull()->and($customers[$this->customer])->toBe('+94771234567');

    // The old database is kept, and the tenant stays suspended until a person reactivates it.
    $record = RestoreRecord::query()->where('kind', 'restore')->sole();
    expect(($this->databases)())->toContain($oldDatabase)
        ->and($record->status)->toBe('succeeded')->and($record->checks['old_database'])->toBe($oldDatabase)
        ->and($record->checks['new_database'])->toBe(($this->pointer)($this->tenant)['database_name'])->not->toBe($oldDatabase)
        ->and($record->checks['anonymised_again'])->toBe(1)
        ->and(BackupRecord::query()->whereKey($record->checks['safety_backup_id'])->value('status'))->toBe('succeeded')
        ->and($this->tenant->refresh()->status)->toBe(TenantStatus::Suspended);
    $audit = DB::connection('control')->table('platform_audit_logs')->where('action', 'tenant.restored')->sole();
    expect(json_encode($audit))->not->toContain('rms_test_');

    // Old sessions are over; after a new sign-in it trades again.
    $this->tenant->transitionTo(TenantStatus::Active);
    ($this->req)('cashier', 'GET', '/customers')->assertUnauthorized();
    $this->tokens = [];
    expect(($this->onHand)($this->cola))->toBe('17.000'); // 20 - 3 sold; this refund did not restock
    ($this->paid)([($this->teaLine)(1)]);

    // History stays append-only for the tenant's own role.
    foreach (['UPDATE stock_movements SET quantity = 0', 'DELETE FROM audit_logs', 'CREATE TABLE x (id int)'] as $sql) {
        expect(fn () => ($this->in)(fn () => DB::connection('tenant')->statement($sql)))->toThrow(QueryException::class);
    }
});

it('refuses wrong keys, damaged files, files of another tenant and active tenants', function () {
    $other = $this->newTenant('Other Cafe');
    expect(($this->cmd)('rms:backup:run')[0])->toBe(0);
    $file = ($this->newest)($this->tenant);
    $state = fn () => [($this->print)($this->tenant), ($this->pointer)($this->tenant), ($this->databases)()];
    $before = $state();
    $bytes = file_get_contents($file);
    $bad = function (string $name, string $content) {
        file_put_contents("{$this->tmp}/{$name}", $content);

        return "{$this->tmp}/{$name}";
    };
    $refused = function (string $expected, string $file, array $extra = []) {
        [$exit, $out] = ($this->restore)($file, $extra);
        expect($exit)->toBe(1)->and($out)->toContain($expected);
    };

    $refused('Suspend the tenant first', $file);
    ($this->suspend)();

    $wrongKey = $bad('wrong.key', base64_encode(sodium_crypto_box_secretkey(sodium_crypto_box_keypair())));
    $refused('does not open this backup', $file, ['--private-key' => $wrongKey]);
    $refused('not found', $file, ['--private-key' => null]);

    $changed = $bytes;
    $middle = intdiv(strlen($bytes), 2);
    $changed[$middle] = chr(ord($bytes[$middle]) ^ 1);
    $refused('damaged', $bad('changed.rmsb', $changed));
    $refused('damaged', $bad('short.rmsb', substr($bytes, 0, -100)));
    $refused('damaged', $bad('long.rmsb', $bytes.'x'));
    $header = str_replace('"format":1', '"format":2', $bytes);
    expect($header)->not->toBe($bytes);
    $refused('damaged', $bad('header.rmsb', $header));
    $refused('not an RMS backup', $bad('text.rmsb', 'hello, this is not a backup file'));

    $refused('belongs to another database', ($this->newest)($other));
    $refused('belongs to another database', ($this->newest)(null));
    $refused('SHA-256', $file, ['--sha256' => str_repeat('0', 64)]);

    $key = config('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    $refused('different APP_KEY', $file);
    config(['app.key' => $key]);

    // A valid file that nobody recorded could have been made by anyone who has the public key.
    BackupRecord::query()->where('tenant_id', $this->tenant->id)->sole()->delete();
    $refused('not in the records', $file);

    expect($state())->toBe($before)
        ->and(($this->restore)($file, ['--sha256' => hash_file('sha256', $file)])[0])->toBe(0);

    // Undo, as in docs/backup-restore.md: point back to the old database, which is as it was.
    $point = fn (string $database) => DB::connection('control')->table('tenant_database_connections')
        ->where('tenant_id', $this->tenant->id)->update(['database_name' => $database]);
    $point($before[1]['database_name']);
    expect(($this->print)($this->tenant))->toBe($before[0]);

    // The current database is lost: a restore works only when told to skip the safety backup, and says what it could not check.
    $point('rms_test_missing');
    $sha = ['--sha256' => hash_file('sha256', $file)];
    expect(($this->restore)($file, $sha)[0])->toBe(1);
    [$exit, $out] = ($this->restore)($file, $sha + ['--skip-safety-backup' => true]);
    expect($exit)->toBe(0, $out)->and($out)->toContain('must be anonymised again by hand')
        ->and(($this->print)($this->tenant)['users'])->toBe($before[0]['users']);
});

it('leaves the tenant on its current database when any step before the switch fails', function () {
    trade($this);
    app(BackupService::class)->backup($this->tenant);
    $file = ($this->newest)($this->tenant);
    ($this->suspend)();
    disconnectTenant();
    $state = fn () => [($this->print)($this->tenant), ($this->pointer)($this->tenant), ($this->databases)()];
    $before = $state();
    $key = Keys::readPrivate($this->keyFile);

    foreach (['verify', 'suspended', 'sessions', 'safety_backup', 'create_database', 'restore_data', 'compare', 'migrate', 'clean_up', 'role_checks', 'switch'] as $at) {
        $service = app(RestoreService::class);
        $service->onStep = fn (string $step) => $step === $at ? throw new RuntimeException('forced') : null;

        expect(fn () => $service->tenant($this->tenant, $file, $key))->toThrow(BackupFailed::class, "Stopped at step '{$at}'");
        $record = RestoreRecord::query()->orderByDesc('started_at')->orderByDesc('id')->first();
        expect($record->status)->toBe('failed', $at)->and($record->checks['failed_step'])->toBe($at)
            ->and($state())->toBe($before, $at);
    }

    // Reactivated during the restore: the switch itself refuses and rolls back.
    $service = app(RestoreService::class);
    $service->onStep = fn (string $step) => $step === 'switch' ? $this->tenant->refresh()->transitionTo(TenantStatus::Active) : null;
    expect(fn () => $service->tenant($this->tenant, $file, $key))->toThrow(BackupFailed::class, 'changed while');
    expect($state())->toBe($before);
    ($this->req)('cashier', 'GET', '/customers')->assertOk();
});
