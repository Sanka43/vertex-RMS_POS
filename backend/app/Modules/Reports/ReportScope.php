<?php

namespace App\Modules\Reports;

use App\Core\Authorization\Access;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Common report query (docs/m8-spec.md "Reports"): from/to (inclusive, max 366 days, default last 7 days),
 * branch_ids[] (default all permitted; any other id is a 403), format=csv (needs reports.export).
 */
final class ReportScope
{
    /** @param list<string> $branchIds */
    private function __construct(public readonly string $from, public readonly string $to, public readonly array $branchIds,
        public readonly bool $csv, public readonly array $filters) {}

    public static function from(Request $request, Access $access, string $permission = 'reports.view'): self
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'branch_ids' => ['nullable', 'array', 'max:100'], 'branch_ids.*' => ['uuid'], 'format' => ['nullable', 'in:json,csv'],
        ]);
        $user = $request->user();
        $permitted = $access->branchIds($user, $permission);
        $ids = array_values(array_unique($data['branch_ids'] ?? $permitted));
        if ($ids === [] || array_diff($ids, $permitted)) {
            throw new AuthorizationException;
        }
        $csv = ($data['format'] ?? 'json') === 'csv';
        if ($csv && ! $access->holdsAnywhere($user, 'reports.export')) {
            throw new AuthorizationException;
        }
        // Export is branch-scoped like view: every requested branch must allow it.
        if ($csv && array_diff($ids, $access->branchIds($user, 'reports.export'))) {
            throw new AuthorizationException;
        }

        $tz = Branch::query()->whereIn('id', $ids)->value('timezone') ?: config('rms.default_timezone', 'Asia/Colombo');
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to']) : CarbonImmutable::now($tz)->startOfDay();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from']) : $to->subDays(6);
        if ($from->gt($to)) {
            throw ValidationException::withMessages(['from' => 'The start date must be on or before the end date.']);
        }
        if ($from->diffInDays($to) > 365) {
            throw new RuleViolation('range_too_large', 'Reports cover at most 366 days.', 422);
        }

        return new self($from->toDateString(), $to->toDateString(), $ids, $csv,
            ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'branch_ids' => $ids]);
    }

    /** Timezones of the selected branches: one name, or "per branch" when they differ (decision 16). */
    public function timezone(): string
    {
        $zones = Branch::query()->whereIn('id', $this->branchIds)->distinct()->pluck('timezone')->filter()->values();

        return $zones->count() === 1 ? $zones[0] : ($zones->isEmpty() ? config('rms.default_timezone', 'Asia/Colombo') : 'per branch');
    }
}
