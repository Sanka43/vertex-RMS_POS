<?php

namespace App\Core\Backup;

use App\Core\Tenant\Tenant;

/** The one place that decides whether backups are healthy. Used by rms:backup:status and the platform API. */
class BackupHealth
{
    /** @return array{healthy: bool, databases: list<array<string, mixed>>, last_drill: array{date: string, status: string}|null} */
    public function report(): array
    {
        $databases = [$this->state(null), ...BackupService::tenants()->map(fn (Tenant $t) => $this->state($t))->all()];
        $drill = RestoreRecord::query()->where('kind', 'drill')->whereNotNull('finished_at')->orderByDesc('finished_at')->first();

        return [
            'healthy' => collect($databases)->every(fn ($d) => $d['state'] === 'ok' && $d['copy_status'] === 'succeeded'),
            'databases' => $databases,
            'last_drill' => $drill ? ['date' => $drill->finished_at->toIso8601String(), 'status' => $drill->status] : null,
        ];
    }

    /** No paths, file names, hosts or database names, so the platform API can return it as it is. */
    private function state(?Tenant $tenant): array
    {
        $finished = fn () => BackupRecord::query()->where('tenant_id', $tenant?->id)->where('status', '<>', 'running')
            ->orderByDesc('finished_at')->orderByDesc('id');
        $last = $finished()->first();
        $good = $finished()->where('status', 'succeeded')->first();
        // Age counts from the start: that is when the data was read.
        $age = $good ? (int) floor($good->started_at->diffInMinutes(now())) : null;

        return [
            'tenant_id' => $tenant?->id,
            'slug' => $tenant?->slug,
            'name' => $tenant->name ?? 'Platform (control)',
            'state' => match (true) {
                $last?->status === 'failed' => 'failed',
                $age === null => 'never',
                $age > config('rms.backup.late_after_minutes') => 'late',
                default => 'ok',
            },
            'last_success_at' => $good?->started_at->toIso8601String(),
            'age_minutes' => $age,
            'size_bytes' => $good?->size_bytes,
            'copy_status' => $good?->copy_status,
        ];
    }
}
