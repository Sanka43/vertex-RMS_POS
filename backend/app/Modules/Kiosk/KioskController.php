<?php

namespace App\Modules\Kiosk;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Staff side of the kiosk (docs/m13-spec.md §c decisions 1 and 4): devices, pairing, branch kiosk settings. Branch-scoped, `kiosk.manage`. */
class KioskController
{
    public function __construct(private Access $access, private KioskService $service) {}

    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kiosk.manage', $branch);
        $rows = Kiosk::query()->where('branch_id', $branch->id)->orderBy('kiosk_code')->get();

        return ApiResponse::ok($rows->map(fn (Kiosk $k) => self::present($k))->all());
    }

    public function store(Request $request, Branch $branch): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'kiosk.manage', $branch);
        $data = $request->validate([
            'kiosk_code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/'],
            'name' => ['required', 'string', 'max:80', 'regex:/\S/'],
        ]);
        if (Kiosk::query()->where('branch_id', $branch->id)->whereRaw('lower(kiosk_code) = ?', [strtolower($data['kiosk_code'])])->exists()) {
            throw ValidationException::withMessages(['kiosk_code' => 'This branch already has a kiosk with this code.']);
        }
        $k = DB::connection('tenant')->transaction(function () use ($branch, $user, $data) {
            $k = Kiosk::query()->create($data + ['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'status' => 'active', 'created_by' => $user->id]);
            Audit::created($k, $branch->id);

            return $k;
        });

        return ApiResponse::ok(self::present($k->refresh()), 'Kiosk added.', 201);
    }

    /** PATCH: rename or disable/enable. Disabling cuts the device off at once (401). */
    public function update(Request $request, Branch $branch, string $kiosk): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kiosk.manage', $branch);
        $k = $this->find($branch, $kiosk);
        $data = $request->validate(['name' => ['sometimes', 'string', 'max:80', 'regex:/\S/'], 'status' => ['sometimes', Rule::in(Kiosk::STATUSES)]]);
        DB::connection('tenant')->transaction(fn () => Audit::saveWithTrail($k->fill($data), $branch->id));

        return ApiResponse::ok(self::present($k->refresh()), 'Kiosk updated.');
    }

    /** POST pair: first pairing or re-pair (rotates the token; the old device stops working). The token is shown only in this response. */
    public function pair(Request $request, Branch $branch, string $kiosk): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kiosk.manage', $branch);
        [$token, $k] = DB::connection('tenant')->transaction(function () use ($branch, $kiosk) {
            $k = Kiosk::query()->where('branch_id', $branch->id)->lockForUpdate()->find($kiosk) ?? throw new RuleViolation('not_found', 'Kiosk not found.', 404);
            if ($k->status !== 'active') {
                throw new RuleViolation('kiosk_disabled', 'Enable this kiosk before pairing it.', 409);
            }
            $repair = $k->paired_at !== null;
            $token = $this->service->pair($k);
            $k->save();
            Audit::record($repair ? 'kiosk_repaired' : 'kiosk_paired', $k, [], ['paired_at' => $k->paired_at], $branch->id);

            return [$token, $k];
        });

        return ApiResponse::ok(self::present($k->refresh()) + ['device_token' => $token], 'Kiosk paired. Enter this code on the device now; it is not shown again.');
    }

    public function settings(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kiosk.manage', $branch);

        return ApiResponse::ok(self::presentSettings(KioskService::settings($branch)));
    }

    public function updateSettings(Request $request, Branch $branch): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'kiosk.manage', $branch);
        $data = $request->validate([
            'send_to_kitchen' => ['sometimes', Rule::in(KioskSettings::SEND_TO_KITCHEN)],
            'unpaid_timeout_min' => ['sometimes', 'integer', 'between:5,240'],
        ]);
        $s = KioskService::settings($branch);
        DB::connection('tenant')->transaction(function () use ($s, $branch, $user, $data) {
            $new = ! $s->exists;
            $s->fill($data + ['updated_by' => $user->id]);
            if ($new) {
                $s->save();
                Audit::created($s, $branch->id);
            } else {
                Audit::saveWithTrail($s, $branch->id);
            }
        });

        return ApiResponse::ok(self::presentSettings($s->refresh()), 'Kiosk settings saved.');
    }

    private function find(Branch $branch, string $id): Kiosk
    {
        return Kiosk::query()->where('branch_id', $branch->id)->find($id) ?? throw new RuleViolation('not_found', 'Kiosk not found.', 404);
    }

    public static function present(Kiosk $k): array
    {
        return ['id' => $k->id, 'branch_id' => $k->branch_id, 'kiosk_code' => $k->kiosk_code, 'name' => $k->name, 'status' => $k->status,
            'paired' => $k->paired_at !== null, 'paired_at' => $k->paired_at?->toIso8601String(), 'last_seen_at' => $k->last_seen_at?->toIso8601String(),
            'created_at' => $k->created_at?->toIso8601String()];
    }

    private static function presentSettings(KioskSettings $s): array
    {
        return ['branch_id' => $s->branch_id, 'configured' => $s->exists, 'send_to_kitchen' => $s->send_to_kitchen, 'unpaid_timeout_min' => (int) $s->unpaid_timeout_min];
    }
}
