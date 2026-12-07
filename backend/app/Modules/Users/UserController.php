<?php

namespace App\Modules\Users;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Modules\Business\Branch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class UserController
{
    public function __construct(private Access $access, private UserGuard $guard) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        $query = User::query()->orderBy('name');

        // Scoped viewers (branch or business managers) see only people, and only the
        // role assignments, inside their own scope.
        if ($this->access->allows($actor, 'users.view')) {
            $query->with('assignments.role:id,name');
        } else {
            $grants = $this->access->grants($actor)->where('permission_code', 'users.view');
            $businessIds = $grants->whereNull('branch_id')->pluck('business_id')->filter()->values()->all();
            $branchIds = $this->access->branchIds($actor, 'users.view');
            $inScope = fn ($q) => $q->where(fn ($w) => $w
                ->whereIn('branch_id', $branchIds)
                ->orWhere(fn ($b) => $b->whereNull('branch_id')->whereIn('business_id', $businessIds)));

            $query->whereHas('assignments', $inScope)
                ->with(['assignments' => $inScope, 'assignments.role:id,name']);
        }

        $page = $query->paginate(25);

        return ApiResponse::ok($page->items(), meta: ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $assignments = $this->resolveAssignments($request->user(), $data['roles']);

        $user = DB::connection('tenant')->transaction(function () use ($data, $assignments) {
            $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'phone' => $data['phone'] ?? null, 'password_hash' => $data['password']]);
            $user->assignments()->createMany($assignments);
            Audit::record('created', $user, null, $user->attributesToArray() + ['roles' => $assignments]);

            return $user;
        });

        return ApiResponse::ok($user->refresh()->load('assignments.role:id,name'), 'User created', 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();

        if (! $this->guard->canManage($actor, $user)) {
            throw new AuthorizationException;
        }

        $data = $this->validated($request, $user);

        if ($actor->is($user) && (isset($data['roles']) || isset($data['status']))) {
            throw ValidationException::withMessages(['roles' => 'You cannot change your own access.']);
        }

        // Changing your own password needs the current one, so a stolen token alone can't lock you out.
        if ($actor->is($user) && isset($data['password'])
            && ! Hash::check((string) $request->input('current_password'), $user->password_hash)) {
            throw ValidationException::withMessages(['current_password' => 'The current password is not correct.']);
        }

        $assignments = isset($data['roles']) ? $this->resolveAssignments($actor, $data['roles']) : null;

        DB::connection('tenant')->transaction(function () use ($user, $data, $assignments) {
            $user->fill(array_intersect_key($data, array_flip(['name', 'email', 'phone', 'status'])));
            Audit::saveWithTrail($user);

            if (isset($data['password'])) {
                $user->forceFill(['password_hash' => $data['password']])->save();
                Audit::record('password_changed', $user);
            }

            if ($assignments !== null) {
                $old = $user->assignments()->get(['role_id', 'business_id', 'branch_id'])->toArray();
                $user->assignments()->delete();
                $user->assignments()->createMany($assignments);
                Audit::record('roles_changed', $user, ['roles' => $old], ['roles' => $assignments]);
            }

            if (isset($data['password']) || ($data['status'] ?? null) === 'disabled') {
                $user->tokens()->delete();
            }
        });

        return ApiResponse::ok($user->load('assignments.role:id,name'), 'User updated');
    }

    private function validated(Request $request, ?User $user): array
    {
        if ($request->has('email')) {
            $request->merge(['email' => Str::lower((string) $request->input('email'))]);
        }
        $required = $user ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:150'],
            'email' => [$required, 'email', 'max:255', Rule::unique('tenant.users')->ignore($user?->id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => [$required, Password::min(10)],
            'current_password' => ['sometimes', 'string', 'max:200'],
            'status' => ['sometimes', Rule::in(['active', 'disabled'])],
            'roles' => [$required, 'array', 'min:1', 'max:50'],
            'roles.*.role_id' => ['required', 'uuid', Rule::exists('tenant.roles', 'id')],
            'roles.*.business_id' => ['nullable', 'uuid', Rule::exists('tenant.businesses', 'id')],
            'roles.*.branch_id' => ['nullable', 'uuid', Rule::exists('tenant.branches', 'id')],
        ]);
    }

    /** Fill in each branch's business and refuse anything the actor may not grant. */
    private function resolveAssignments(User $actor, array $requested): array
    {
        return collect($requested)->map(function (array $item) use ($actor) {
            $branchId = $item['branch_id'] ?? null;
            $businessId = $branchId ? Branch::query()->findOrFail($branchId)->business_id : ($item['business_id'] ?? null);
            $role = Role::query()->with('permissions')->findOrFail($item['role_id']);

            if (! $this->guard->canGrant($actor, $role, $businessId, $branchId)) {
                throw new AuthorizationException;
            }

            return ['role_id' => $role->id, 'business_id' => $businessId, 'branch_id' => $branchId];
        })->unique(fn ($a) => implode('|', $a))->values()->all();
    }
}
