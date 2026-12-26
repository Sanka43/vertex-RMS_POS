<?php

namespace App\Modules\Reservations;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Customers\Customer;
use App\Modules\Customers\CustomerService;
use App\Modules\Integrations\Notifier;
use App\Modules\Pos\OrderActions;
use App\Modules\Pos\PosService;
use App\Modules\Tables\DiningTable;
use App\Modules\Users\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Reservations and waitlist rules (docs/m13-spec.md §a, decisions 1–5). Callers run inside a tenant transaction. */
class ReservationService
{
    public function __construct(private PosService $pos, private OrderActions $orders, private CustomerService $customers, private Access $access) {}

    public static function timezone(Branch $branch): string
    {
        return $branch->timezone ?: config('rms.default_timezone', 'Asia/Colombo');
    }

    /** Branch-local day [start, end) in UTC. */
    public static function day(Branch $branch, ?string $date): array
    {
        $tz = self::timezone($branch);
        $d = $date ? CarbonImmutable::parse($date, $tz)->startOfDay() : CarbonImmutable::now($tz)->startOfDay();

        return [$d->utc(), $d->addDay()->utc()];
    }

    /** Customer must belong to the branch's business; anything else is a 422 on customer_id. */
    public function customer(Branch $branch, ?string $id): ?Customer
    {
        if ($id === null) {
            return null;
        }
        $c = Customer::query()->where('business_id', $branch->business_id)->find($id);
        if (! $c || $c->isAnonymised()) {
            throw ValidationException::withMessages(['customer_id' => 'The selected customer is invalid.']);
        }

        return $c;
    }

    /** Lock the table and check branch, archive, capacity and time overlap (decision 3). */
    public function checkTable(Branch $branch, string $tableId, int $party, CarbonInterface $start, int $minutes, ?string $exceptId = null): DiningTable
    {
        $table = DiningTable::query()->where('branch_id', $branch->id)->lockForUpdate()->find($tableId);
        if (! $table || $table->archived_at !== null) {
            throw ValidationException::withMessages(['table_id' => 'The selected table is invalid.']);
        }
        if ($party > $table->seats) {
            throw new RuleViolation('reservation_capacity', "Table {$table->code} seats {$table->seats}.", 422, ['seats' => $table->seats]);
        }
        $start = CarbonImmutable::instance($start)->utc();
        $end = $start->addMinutes($minutes);
        $clash = Reservation::query()->where('table_id', $table->id)->whereIn('status', Reservation::ACTIVE)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->where('starts_at', '<', $end)
            ->whereRaw("starts_at + duration_minutes * interval '1 minute' > ?", [$start])
            ->first(['id', 'starts_at']);
        if ($clash) {
            throw new RuleViolation('reservation_table_conflict', "Table {$table->code} is already reserved at that time.", 409, ['reservation_id' => $clash->id]);
        }

        return $table;
    }

    public function create(User $user, Branch $branch, array $data): Reservation
    {
        $customer = $this->customer($branch, $data['customer_id'] ?? null);
        $phone = CustomerService::normalisePhone($data['guest_phone'] ?? null) ?? $customer?->phone;
        $minutes = (int) ($data['duration_minutes'] ?? $branch->reservation_default_minutes ?? 90);
        $start = CarbonImmutable::parse($data['starts_at'])->utc();
        if ($data['table_id'] ?? null) {
            $this->checkTable($branch, $data['table_id'], (int) $data['party_size'], $start, $minutes);
        }
        $r = Reservation::create([
            'business_id' => $branch->business_id, 'branch_id' => $branch->id, 'customer_id' => $customer?->id,
            'guest_name' => trim($data['guest_name'] ?? '') !== '' ? trim($data['guest_name']) : trim(($customer?->first_name ?? '').' '.($customer?->last_name ?? '')),
            'guest_phone' => $phone, 'party_size' => $data['party_size'], 'starts_at' => $start, 'duration_minutes' => $minutes,
            'special_requests' => $data['special_requests'] ?? null, 'status' => $data['status'] ?? 'pending', 'table_id' => $data['table_id'] ?? null,
            'source' => $data['source'] ?? 'phone', 'created_by' => $user->id,
        ]);
        if (trim($r->guest_name) === '') {
            throw ValidationException::withMessages(['guest_name' => 'Enter the guest name.']);
        }
        Audit::created($r, $branch->id);

        return $r;
    }

    /** Edit details while pending/confirmed; the table slot is re-checked when time, size or table change. */
    public function update(Branch $branch, Reservation $r, array $data): Reservation
    {
        if (! in_array($r->status, ['pending', 'confirmed'], true)) {
            throw new RuleViolation('reservation_not_editable', 'Only pending or confirmed reservations can be edited.', 409);
        }
        if (array_key_exists('customer_id', $data)) {
            $data['customer_id'] = $this->customer($branch, $data['customer_id'])?->id;
        }
        if (array_key_exists('guest_phone', $data)) {
            $data['guest_phone'] = CustomerService::normalisePhone($data['guest_phone']);
        }
        if (isset($data['starts_at'])) {
            $data['starts_at'] = CarbonImmutable::parse($data['starts_at'])->utc();
        }
        $old = $r->only(array_keys($data));
        $r->fill($data);
        if ($r->table_id && $r->isDirty(['table_id', 'starts_at', 'duration_minutes', 'party_size'])) {
            $this->checkTable($branch, $r->table_id, $r->party_size, $r->starts_at, $r->duration_minutes, $r->id);
        }
        $new = $r->getDirty();
        $r->save();
        Audit::record('reservation.updated', $r, array_intersect_key($old, $new), $new, $branch->id);

        return $r;
    }

    /** Decision 2 status flow; seating claims the table and may open a dine-in order (decision 3). */
    public function transition(User $user, Branch $branch, Reservation $r, string $to, array $data): Reservation
    {
        $from = $r->status;
        if (! in_array($to, Reservation::FLOW[$from] ?? [], true)) {
            throw new RuleViolation('reservation_invalid_transition', "A {$from} reservation cannot become {$to}.", 409, ['from' => $from, 'to' => $to]);
        }
        $extra = [];
        if ($to === 'cancelled') {
            $r->cancel_reason = $data['reason'] ?? throw ValidationException::withMessages(['reason' => 'A reason is required to cancel.']);
            $extra['reason'] = $r->cancel_reason;
        }
        if ($to === 'no_show' && $r->starts_at->isFuture()) {
            throw new RuleViolation('reservation_invalid_transition', 'No-show can only be recorded after the reservation time.', 409, ['from' => $from, 'to' => $to]);
        }
        if ($to === 'seated') {
            $tableId = $data['table_id'] ?? $r->table_id ?? throw ValidationException::withMessages(['table_id' => 'Choose a table to seat the guests.']);
            $this->checkTable($branch, $tableId, $r->party_size, $r->starts_at, $r->duration_minutes, $r->id);
            $r->table_id = $tableId;
            if ($data['open_order'] ?? false) {
                $this->pos->authorize($user, 'orders.manage', $branch);
                $order = $this->orders->open($branch, ['order_type' => 'dine_in', 'table_id' => $tableId, 'guest_count' => min(99, $r->party_size),
                    'customer_name' => $r->guest_name, 'customer_phone' => $r->guest_phone, 'note' => $r->special_requests ? mb_substr($r->special_requests, 0, 255) : null]);
                if ($r->customer_id && $this->access->allows($user, 'customers.view', $branch->business_id, $branch->id)) {
                    $this->customers->attach($user, $branch, $order, $r->customer_id);
                    $order->save();
                }
                $r->order_id = $order->id;
                $extra['order_id'] = $order->id;
            } else {
                $this->pos->claimTable($branch, $tableId); // same rule as opening a dine-in order: table must be available
            }
            $r->seated_at = now();
            $extra['table_id'] = $tableId;
        }
        if ($to === 'completed' && $r->order_id === null) {
            $this->pos->releaseTable($r->table_id); // with an order, paying the bill frees the table
        }
        $r->status = $to;
        $r->save();
        Audit::record("reservation.{$to}", $r, ['status' => $from], ['status' => $to] + $extra, $branch->id);
        if ($to === 'confirmed') {
            // M14b: no guest name or phone in notifications or webhooks.
            app(Notifier::class)->event('reservation_confirmed', 'Reservation confirmed', "A reservation for {$r->party_size} at {$r->starts_at->setTimezone($branch->timezone ?: 'Asia/Colombo')->format('D j M H:i')} is confirmed.",
                ['reservation_id' => $r->id, 'party_size' => $r->party_size, 'starts_at' => $r->starts_at->toIso8601String()], $branch->id);
        }

        return $r;
    }

    // ---- Waitlist (decision 4) ----

    /**
     * Decision 9 (M13b): seating never blocks, but warn when another pending/confirmed reservation on this table
     * starts within the branch reservation_default_minutes from now.
     *
     * @return list<array{code:string, starts_at:string, guest_name:string, reservation_id:string}>
     */
    public function seatWarnings(Branch $branch, ?string $tableId, ?string $exceptReservationId = null): array
    {
        if ($tableId === null) {
            return [];
        }
        $now = now()->utc();

        return Reservation::query()->where('branch_id', $branch->id)->where('table_id', $tableId)->whereIn('status', ['pending', 'confirmed'])
            ->when($exceptReservationId, fn ($q, $id) => $q->where('id', '<>', $id))
            ->where('starts_at', '>=', $now)->where('starts_at', '<', $now->copy()->addMinutes((int) ($branch->reservation_default_minutes ?: 90)))
            ->orderBy('starts_at')->get()
            ->map(fn (Reservation $r) => ['code' => 'reservation_soon', 'starts_at' => $r->starts_at->toIso8601String(),
                'guest_name' => $r->guest_name, 'reservation_id' => $r->id])->all();
    }

    /** Average minutes from join to seat of the last 20 entries seated today at the branch, else null. */
    public function averageWait(Branch $branch): ?int
    {
        [$from, $to] = self::day($branch, null);
        $avg = DB::connection('tenant')->query()->fromSub(
            WaitlistEntry::query()->where('branch_id', $branch->id)->where('status', 'seated')
                ->where('seated_at', '>=', $from)->where('seated_at', '<', $to)->orderByDesc('seated_at')->limit(20)
                ->selectRaw('extract(epoch from (seated_at - created_at)) / 60 as m'), 'w')->avg('m');

        return $avg === null ? null : (int) round((float) $avg);
    }

    public function transitionEntry(Branch $branch, WaitlistEntry $e, string $to, array $data): WaitlistEntry
    {
        $from = $e->status;
        if (! in_array($to, WaitlistEntry::FLOW[$from] ?? [], true)) {
            throw new RuleViolation('waitlist_invalid_transition', "A {$from} entry cannot become {$to}.", 409, ['from' => $from, 'to' => $to]);
        }
        $extra = [];
        if ($to === 'seated' && ($data['table_id'] ?? null)) {
            $table = $this->pos->claimTable($branch, $data['table_id']);
            if ($e->party_size > $table->seats) {
                throw new RuleViolation('reservation_capacity', "Table {$table->code} seats {$table->seats}.", 422, ['seats' => $table->seats]);
            }
            $e->table_id = $table->id;
            $extra['table_id'] = $table->id;
        }
        $e->status = $to;
        $e->{['notified' => 'notified_at', 'seated' => 'seated_at', 'left' => 'left_at'][$to]} = now();
        $e->save();
        Audit::record("waitlist.{$to}", $e, ['status' => $from], ['status' => $to] + $extra, $branch->id);

        return $e;
    }
}
