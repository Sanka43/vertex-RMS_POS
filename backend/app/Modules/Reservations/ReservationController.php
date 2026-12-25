<?php

namespace App\Modules\Reservations;

use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Modules\Business\Branch;
use App\Modules\Customers\CustomerNote;
use App\Modules\Tables\DiningTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Reservations (docs/m13-spec.md §a, decisions 1–3, 5). Staff-entered only; branch-scoped. */
class ReservationController
{
    public function __construct(private Access $access, private ReservationService $service) {}

    /** List for one branch-local day (default today), optionally by status. */
    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'reservations.view', $branch);
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'status' => ['nullable', Rule::in(Reservation::STATUSES)]]);
        [$from, $to] = ReservationService::day($branch, $data['date'] ?? null);
        $rows = Reservation::query()->where('branch_id', $branch->id)->where('starts_at', '>=', $from)->where('starts_at', '<', $to)
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->orderBy('starts_at')->limit(500)->get();
        $tables = DiningTable::query()->whereIn('id', $rows->pluck('table_id')->filter()->unique())->get()->keyBy('id');

        return ApiResponse::ok($rows->map(fn ($r) => ReservationPresenter::reservation($r, $tables[$r->table_id] ?? null))->all(), meta: [
            'branch_timezone' => ReservationService::timezone($branch), 'date' => $from->setTimezone(ReservationService::timezone($branch))->toDateString(),
        ]);
    }

    public function show(Request $request, Branch $branch, string $reservation): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'reservations.view', $branch);
        $r = $this->find($branch, $reservation);
        // Decision 5: customer notes (M12a) shown on the detail, only to customer viewers.
        $notes = $r->customer_id && $this->access->allows($user, 'customers.view', $branch->business_id, $branch->id)
            ? CustomerNote::query()->where('customer_id', $r->customer_id)->orderBy('created_at')->get(['id', 'kind', 'body'])->toArray()
            : [];

        return ApiResponse::ok(ReservationPresenter::reservation($r, $this->table($r), ['customer_notes' => $notes]));
    }

    public function store(Request $request, Branch $branch): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'reservations.manage', $branch);
        $data = $request->validate($this->rules(true) + [
            'source' => ['sometimes', Rule::in(Reservation::SOURCES)],
            'status' => ['sometimes', Rule::in(['pending', 'confirmed'])],
        ]);
        $r = DB::connection('tenant')->transaction(fn () => $this->service->create($user, $branch, $data));

        return ApiResponse::ok(ReservationPresenter::reservation($r->refresh(), $this->table($r)), 'Reservation added.', 201);
    }

    public function update(Request $request, Branch $branch, string $reservation): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'reservations.manage', $branch);
        $data = $request->validate($this->rules(false));
        $r = DB::connection('tenant')->transaction(fn () => $this->service->update($branch, $this->find($branch, $reservation, true), $data));

        $warnings = $data['status'] === 'seated' ? $this->service->seatWarnings($branch, $r->table_id, $r->id) : [];

        return ApiResponse::ok(ReservationPresenter::reservation($r->refresh(), $this->table($r)), 'Reservation updated.', meta: ['warnings' => $warnings]);
    }

    /** Body: status (confirmed|seated|completed|cancelled|no_show), reason (cancel), table_id + open_order (seat). */
    public function status(Request $request, Branch $branch, string $reservation): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'reservations.manage', $branch);
        $data = $request->validate([
            'status' => ['required', Rule::in(['confirmed', 'seated', 'completed', 'cancelled', 'no_show'])],
            'reason' => ['required_if:status,cancelled', 'nullable', 'string', 'min:3', 'max:255'],
            'table_id' => ['nullable', 'uuid'],
            'open_order' => ['sometimes', 'boolean'],
        ]);
        $r = DB::connection('tenant')->transaction(fn () => $this->service->transition($user, $branch, $this->find($branch, $reservation, true), $data['status'], $data));

        return ApiResponse::ok(ReservationPresenter::reservation($r->refresh(), $this->table($r)), 'Reservation updated.');
    }

    private function rules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'customer_id' => ['sometimes', 'nullable', 'uuid'],
            'guest_name' => [$create ? 'required_without:customer_id' : 'sometimes', 'nullable', 'string', 'max:80'],
            'guest_phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'party_size' => [$req, 'integer', 'between:1,100'],
            'starts_at' => [$req, 'date', ...($create ? ['after:-1 hour'] : [])],
            'duration_minutes' => ['sometimes', 'integer', 'between:15,720'],
            'special_requests' => ['sometimes', 'nullable', 'string', 'max:500'],
            'table_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    private function find(Branch $branch, string $id, bool $lock = false): Reservation
    {
        return Reservation::query()->where('branch_id', $branch->id)->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    private function table(Reservation $r): ?DiningTable
    {
        return $r->table_id ? DiningTable::query()->find($r->table_id) : null;
    }
}
