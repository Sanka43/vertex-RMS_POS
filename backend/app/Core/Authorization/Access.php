<?php

namespace App\Core\Authorization;

use App\Modules\Business\Branch;
use App\Modules\Users\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Server-side permission checks. A grant has a scope: the whole tenant,
 * one business, or one branch.
 */
class Access
{
    /** @return Collection<int, object{permission_code:string, business_id:?string, branch_id:?string}> */
    public function grants(User $user): Collection
    {
        return DB::connection('tenant')->table('user_roles as ur')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('ur.user_id', $user->id)
            ->get(['p.permission_code', 'ur.business_id', 'ur.branch_id']);
    }

    /** Does any grant of this permission cover the given scope? Both null = tenant-wide. */
    public function allows(User $user, string $permission, ?string $businessId = null, ?string $branchId = null): bool
    {
        return $this->grants($user)->where('permission_code', $permission)->contains(
            fn ($g) => $g->business_id === null
                || ($g->business_id === $businessId && ($g->branch_id === null || $g->branch_id === $branchId))
        );
    }

    public function authorize(User $user, string $permission, ?string $businessId = null, ?string $branchId = null): void
    {
        if (! $this->allows($user, $permission, $businessId, $branchId)) {
            throw new AuthorizationException;
        }
    }

    public function authorizeBranch(User $user, string $permission, Branch $branch): void
    {
        $this->authorize($user, $permission, $branch->business_id, $branch->id);
    }

    /** @return list<string> ids of the branches where the user holds the permission */
    public function branchIds(User $user, string $permission): array
    {
        $grants = $this->grants($user)->where('permission_code', $permission);

        if ($grants->contains(fn ($g) => $g->business_id === null)) {
            return Branch::query()->pluck('id')->all();
        }

        return Branch::query()
            ->whereIn('business_id', $grants->whereNull('branch_id')->pluck('business_id')->all())
            ->orWhereIn('id', $grants->pluck('branch_id')->filter()->all())
            ->pluck('id')->all();
    }

    public function holdsAnywhere(User $user, string $permission): bool
    {
        return $this->grants($user)->contains('permission_code', $permission);
    }
}
