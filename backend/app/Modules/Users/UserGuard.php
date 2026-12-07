<?php

namespace App\Modules\Users;

use App\Core\Authorization\Access;

/** Nobody may hand out, or take control of, more access than they hold themselves. */
class UserGuard
{
    public function __construct(private Access $access) {}

    public function canGrant(User $actor, Role $role, ?string $businessId, ?string $branchId): bool
    {
        return $this->access->allows($actor, 'users.manage', $businessId, $branchId)
            && $role->permissions->every(fn ($p) => $this->access->allows($actor, $p->permission_code, $businessId, $branchId));
    }

    public function canManage(User $actor, User $target): bool
    {
        $assignments = $target->assignments()->with('role.permissions')->get();

        if ($assignments->isEmpty()) {
            return $this->access->allows($actor, 'users.manage');
        }

        return $assignments->every(fn ($a) => $this->canGrant($actor, $a->role, $a->business_id, $a->branch_id));
    }
}
