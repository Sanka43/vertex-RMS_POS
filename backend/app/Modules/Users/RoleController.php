<?php

namespace App\Modules\Users;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RoleController
{
    public function __construct(private Access $access) {}

    public function index(): JsonResponse
    {
        return ApiResponse::ok(Role::query()->with('permissions:id,permission_code')->orderBy('name')->get());
    }

    public function permissions(): JsonResponse
    {
        return ApiResponse::ok(Permission::query()->orderBy('permission_code')->get(['id', 'module_code', 'permission_code', 'description']));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request, new Role);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        if ($role->is_system) {
            throw ValidationException::withMessages(['role' => 'Built-in roles cannot be changed.']);
        }

        return $this->save($request, $role);
    }

    private function save(Request $request, Role $role): JsonResponse
    {
        $actor = $request->user();
        // Roles are shared by every business, so this needs a tenant-wide grant.
        $this->access->authorize($actor, 'roles.manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('tenant.roles')->ignore($role->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['required', 'array'],
            'permissions.*' => ['string', Rule::exists('tenant.permissions', 'permission_code')],
        ]);
        $before = $role->exists ? $role->permissions->pluck('permission_code')->all() : [];

        // Check both what the role gets and what it already had.
        foreach ([...$data['permissions'], ...$before] as $code) {
            if (! $this->access->allows($actor, $code)) {
                throw new AuthorizationException;
            }
        }

        $created = ! $role->exists;
        DB::connection('tenant')->transaction(function () use ($role, $data, $created, $before) {
            $role->fill(['name' => $data['name'], 'description' => $data['description'] ?? null])->save();
            $role->permissions()->sync(Permission::query()->whereIn('permission_code', $data['permissions'])->pluck('id'));
            Audit::record($created ? 'created' : 'updated', $role, $created ? null : ['permissions' => $before], ['name' => $role->name, 'permissions' => $data['permissions']]);
        });

        return ApiResponse::ok($role->refresh()->load('permissions:id,permission_code'), 'Role saved', $created ? 201 : 200);
    }
}
