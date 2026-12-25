<?php

namespace App\Modules\Reservations;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Modules\Business\Branch;
use App\Modules\Customers\CustomerService;
use App\Modules\Tables\DiningTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Walk-in waitlist (docs/m13-spec.md decision 4). */
class WaitlistController
{
    public function __construct(private Access $access, private ReservationService $service) {}

    /** Open entries (waiting/notified) in queue order; `include_closed=1` adds today's seated/left entries. */
    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'reservations.view', $branch);
        [$from] = ReservationService::day($branch, null);
        $rows = WaitlistEntry::query()->where('branch_id', $branch->id)
            ->where(fn ($q) => $q->whereIn('status', WaitlistEntry::OPEN)
                ->when($request->boolean('include_closed'), fn ($w) => $w->orWhere('created_at', '>=', $from)))
            ->orderBy('created_at')->limit(500)->get();
        $avg = $this->service->averageWait($branch);
        $tables = DiningTable::query()->whereIn('id', $rows->pluck('table_id')->filter()->unique())->get()->keyBy('id');
        $pos = 0;
        $out = $rows->map(function ($e) use (&$pos, $avg, $tables) {
            $open = in_array($e->status, WaitlistEntry::OPEN, true);

            return ReservationPresenter::entry($e, $open ? ++$pos : null, $open ? ($e->quoted_wait_minutes ?? $avg) : null, $tables[$e->table_id] ?? null);
        });

        return ApiResponse::ok($out->all(), meta: ['average_wait_minutes' => $avg, 'branch_timezone' => ReservationService::timezone($branch)]);
    }

    public function store(Request $request, Branch $branch): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'reservations.manage', $branch);
        $data = $request->validate([
            'guest_name' => ['required', 'string', 'max:80'], 'guest_phone' => ['nullable', 'string', 'max:20'],
            'party_size' => ['required', 'integer', 'between:1,100'], 'quoted_wait_minutes' => ['nullable', 'integer', 'between:0,600'],
        ]);
        $e = DB::connection('tenant')->transaction(function () use ($branch, $data, $user) {
            $e = WaitlistEntry::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'guest_name' => trim($data['guest_name']),
                'guest_phone' => CustomerService::normalisePhone($data['guest_phone'] ?? null), 'party_size' => $data['party_size'],
                'quoted_wait_minutes' => $data['quoted_wait_minutes'] ?? null, 'status' => 'waiting', 'created_by' => $user->id]);
            Audit::created($e, $branch->id);

            return $e;
        });

        return ApiResponse::ok($this->present($branch, $e->refresh()), 'Added to the waitlist.', 201);
    }

    /** Body: status (notified|seated|left), table_id (optional, seat). */
    public function status(Request $request, Branch $branch, string $entry): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'reservations.manage', $branch);
        $data = $request->validate(['status' => ['required', Rule::in(['notified', 'seated', 'left'])], 'table_id' => ['nullable', 'uuid']]);
        $e = DB::connection('tenant')->transaction(fn () => $this->service->transitionEntry($branch,
            WaitlistEntry::query()->where('branch_id', $branch->id)->lockForUpdate()->findOrFail($entry), $data['status'], $data));

        $warnings = $data['status'] === 'seated' ? $this->service->seatWarnings($branch, $e->table_id) : [];

        return ApiResponse::ok($this->present($branch, $e->refresh()), 'Waitlist updated.', meta: ['warnings' => $warnings]);
    }

    private function present(Branch $branch, WaitlistEntry $e): array
    {
        $open = in_array($e->status, WaitlistEntry::OPEN, true);
        $position = $open ? WaitlistEntry::query()->where('branch_id', $branch->id)->whereIn('status', WaitlistEntry::OPEN)->where('created_at', '<=', $e->created_at)->count() : null;

        return ReservationPresenter::entry($e, $position, $open ? ($e->quoted_wait_minutes ?? $this->service->averageWait($branch)) : null,
            $e->table_id ? DiningTable::query()->find($e->table_id) : null);
    }
}
