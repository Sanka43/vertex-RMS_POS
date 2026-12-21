<?php

use App\Core\Backup\BackupRecord;
use App\Core\Backup\BackupRetention;
use App\Core\Backup\DatabaseLock;
use App\Core\Backup\RestoreRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

require_once __DIR__.'/BackupSetup.php';

/** docs/m9-spec.md area 1: the rms:backup:* commands. */
beforeEach(function () {
    $this->tenant = $this->newTenant('Backup Cafe');
    backupSetup($this);
    $this->status = fn () => json_decode(($this->cmd)('rms:backup:status', ['--json' => true])[1], true, flags: JSON_THROW_ON_ERROR);
});
afterEach(fn () => File::deleteDirectory($this->tmp));

it('backs up tenants and then control, encrypted, copied and recorded', function () {
    expect(($this->status)()['healthy'])->toBeFalse();
    [$exit, $out] = ($this->cmd)('rms:backup:run', ['--kind' => 'scheduled']);
    expect($exit)->toBe(0, $out)->and(strpos($out, 'control: ok'))->toBeGreaterThan(strpos($out, $this->tenant->slug.': ok'));

    $records = BackupRecord::query()->get();
    expect($records)->toHaveCount(2)->and($records->pluck('kind')->unique()->all())->toBe(['scheduled']);
    foreach ($records as $r) {
        $bytes = file_get_contents("{$this->folder}/{$r->file_name}");
        expect($r->status)->toBe('succeeded')->and($r->copy_status)->toBe('succeeded')
            ->and(hash('sha256', $bytes))->toBe($r->sha256)->and(strlen($bytes))->toBe($r->size_bytes)
            ->and(hash_file('sha256', "{$this->second}/{$r->file_name}"))->toBe($r->sha256);
        foreach (['PGDMP', 'CREATE TABLE', (string) config('app.key')] as $plain) {
            expect(str_contains($bytes, $plain))->toBeFalse();
        }
    }
    expect(glob("{$this->folder}/*.partial"))->toBe([]);

    [$exit, $out] = ($this->cmd)('rms:backup:verify', ['file' => ($this->newest)($this->tenant), '--private-key' => $this->keyFile]);
    expect($exit)->toBe(0, $out)->and($out)->toContain('yes, same file');

    $status = ($this->status)();
    expect($status['healthy'])->toBeTrue()->and(array_column($status['databases'], 'state'))->toBe(['ok', 'ok'])
        ->and(json_encode($status))->not->toContain('rms_test_')->not->toContain('.rmsb');
});

it('reports late backups and a missing second copy', function () {
    ($this->cmd)('rms:backup:run');
    $this->travel(5 * 60 - 1)->minutes();
    expect(($this->cmd)('rms:backup:status')[0])->toBe(0);
    $this->travel(2)->minutes();
    expect(($this->cmd)('rms:backup:status')[0])->toBe(1)->and(($this->status)()['databases'][0]['state'])->toBe('late');
    $this->travelBack();

    // The second disk is not mounted: the backup itself is good, but the command and the status say so.
    config(['rms.backup.copy_path' => "{$this->tmp}/unplugged"]);
    [$exit, $out] = ($this->cmd)('rms:backup:run', ['--control' => true]);
    expect($exit)->toBe(1)->and($out)->toContain('second location failed')
        ->and(BackupRecord::query()->orderByDesc('id')->first()->only('status', 'copy_status'))->toBe(['status' => 'succeeded', 'copy_status' => 'failed'])
        ->and(($this->status)()['healthy'])->toBeFalse();

    config(['rms.backup.copy_path' => '']);
    ($this->cmd)('rms:backup:run');
    expect(($this->status)()['healthy'])->toBeFalse()->and(($this->status)()['databases'][0]['copy_status'])->toBe('not_configured');

    config(['rms.backup.path' => '']);
    expect(($this->cmd)('rms:backup:run')[0])->toBe(1);
});

it('carries on with the other databases when one backup fails', function () {
    DB::connection('control')->table('tenant_database_connections')->update(['database_name' => 'rms_test_missing']);
    [$exit, $out] = ($this->cmd)('rms:backup:run');
    expect($exit)->toBe(1)->and($out)->toContain('control: ok')->not->toContain('rms_test_missing')->not->toContain('SQLSTATE');
    $failed = BackupRecord::query()->where('tenant_id', $this->tenant->id)->sole();
    expect($failed->status)->toBe('failed')->and($failed->failed_step)->toBe('connect')
        ->and(($this->status)()['databases'][1]['state'])->toBe('failed');
});

it('never runs two jobs on the same database at once', function () {
    config(['rms.backup.lock_wait_seconds' => 1]);
    (new DatabaseLock)->run($this->tenant->id, function () {
        // Another process has its own DatabaseLock and its own session.
        app()->forgetInstance(DatabaseLock::class);
        [$exit, $out] = ($this->cmd)('rms:backup:run', ['slug' => $this->tenant->slug]);
        expect($exit)->toBe(1)->and($out)->toContain('is running');
    });
    expect(($this->cmd)('rms:backup:run', ['slug' => $this->tenant->slug])[0])->toBe(0);
});

it('keeps 7 days in full, then daily, then weekly, and never the last three', function () {
    $this->travelTo(now('UTC')->startOfDay()->addHours(13));
    $make = function (?string $tenant, $at) {
        $id = (string) Str::uuid7();
        $name = ($tenant ? "tenant-{$tenant}" : 'control').'_'.$at->format('Ymd\THis\Z')."_{$id}.rmsb";
        foreach ([$this->folder, $this->second] as $folder) {
            file_put_contents("{$folder}/{$name}", 'x');
        }
        BackupRecord::create(['id' => $id, 'tenant_id' => $tenant, 'kind' => 'scheduled', 'status' => 'succeeded', 'copy_status' => 'succeeded',
            'file_name' => $name, 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'started_at' => $at, 'finished_at' => $at]);
    };
    for ($hours = 1; $hours < 24 * 100; $hours += 12) { // Two a day, at 12:00 and 00:00, for 100 days.
        $make(null, now('UTC')->subHours($hours));
    }
    foreach ([200, 201, 202, 203] as $days) { // A cancelled tenant with only old backups.
        $make($this->tenant->id, now('UTC')->subDays($days));
    }

    $kept = fn (?string $tenant) => BackupRecord::query()->where('tenant_id', $tenant)->whereNull('pruned_at')->orderByDesc('started_at')->get();
    expect(($this->cmd)('rms:backup:prune', ['--dry-run' => true])[0])->toBe(0)->and($kept($this->tenant->id))->toHaveCount(4);
    expect(($this->cmd)('rms:backup:prune')[0])->toBe(0);

    $ages = $kept(null)->map(fn ($r) => $r->started_at->diffInDays(now()));
    $daily = $kept(null)->filter(fn ($r) => $r->started_at->diffInDays(now()) > 7 && $r->started_at->diffInDays(now()) <= 30);
    expect($kept($this->tenant->id))->toHaveCount(3)
        ->and($ages->filter(fn ($d) => $d <= 7))->toHaveCount(14)
        ->and($daily->count())->toBeGreaterThanOrEqual(22)
        ->and($daily->map(fn ($r) => $r->started_at->utc()->toDateString())->unique())->toHaveCount($daily->count())
        ->and($ages->filter(fn ($d) => $d > 30)->count())->toBeGreaterThanOrEqual(7)->toBeLessThanOrEqual(9)
        ->and($ages->max())->toBeLessThanOrEqual(84)
        ->and(app(BackupRetention::class)->expired())->toHaveCount(0);

    $names = BackupRecord::query()->whereNull('pruned_at')->pluck('file_name')->all();
    foreach ([$this->folder, $this->second] as $folder) {
        expect(array_values(array_diff(scandir($folder), ['.', '..'])))->toEqualCanonicalizing($names);
    }
});

it('creates a key pair once, outside the project, without printing the private key', function () {
    $out = "{$this->tmp}/new.key";
    [$exit, $text] = ($this->cmd)('rms:backup:keygen', ['--private-out' => $out]);
    $private = file_get_contents($out);
    preg_match('/RMS_BACKUP_PUBLIC_KEY=(\S+)/', $text, $m);
    expect($exit)->toBe(0)->and(str_contains($text, $private))->toBeFalse()
        ->and(base64_decode($m[1]) === sodium_crypto_box_publickey_from_secretkey(base64_decode($private)))->toBeTrue();

    expect(($this->cmd)('rms:backup:keygen', ['--private-out' => $out])[0])->not->toBe(0)
        ->and(file_get_contents($out) === $private)->toBeTrue()
        ->and(($this->cmd)('rms:backup:keygen', ['--private-out' => base_path('never.key')])[0])->not->toBe(0)
        ->and(file_exists(base_path('never.key')))->toBeFalse();
});

it('drills every backup in temporary databases and removes only those', function () {
    ($this->cmd)('rms:backup:run');
    $state = fn () => [($this->print)($this->tenant), ($this->pointer)($this->tenant), ($this->databases)('rms%')];
    $before = $state();
    [$exit, $out] = ($this->cmd)('rms:backup:drill', ['--private-key' => $this->keyFile]);
    expect($exit)->toBe(0, $out)
        ->and(RestoreRecord::query()->where('kind', 'drill')->pluck('status')->all())->toBe(['succeeded', 'succeeded'])
        ->and($state())->toBe($before)
        ->and(($this->status)()['last_drill']['status'])->toBe('succeeded');
});

it('backs up control straight after a tenant is created', function () {
    $this->newTenant('Later Cafe');
    expect(BackupRecord::query()->sole()->only('tenant_id', 'status'))->toBe(['tenant_id' => null, 'status' => 'succeeded']);
});
