<?php

namespace App\Modules\Menu;

use App\Core\Authorization\Access;
use App\Modules\Business\Business;
use App\Modules\Users\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who may read or edit a business's shared menu.
 * Read: menu.view at tenant scope, at the business, or at any branch of it.
 * Write: menu.manage at tenant or business scope only (a branch manager cannot edit the shared menu).
 */
class MenuScope
{
    public function __construct(private Access $access) {}

    /** @return list<string> */
    public function viewableBusinessIds(User $user): array
    {
        $grants = $this->access->grants($user)->where('permission_code', 'menu.view');

        if ($grants->contains(fn ($g) => $g->business_id === null)) {
            return Business::query()->pluck('id')->all();
        }

        // Branch assignments also carry their business_id, so this covers business and branch grants.
        return $grants->pluck('business_id')->filter()->unique()->values()->all();
    }

    public function authorizeView(User $user, string $businessId): void
    {
        if (! in_array($businessId, $this->viewableBusinessIds($user), true)) {
            throw new AuthorizationException;
        }
    }

    public function authorizeManage(User $user, string $businessId): void
    {
        $this->access->authorize($user, 'menu.manage', $businessId);
    }

    /** The business a list is for: `business_id`, or the only one the user can see. */
    public function businessForList(Request $request): string
    {
        $visible = $this->viewableBusinessIds($request->user());
        $requested = $request->validate(['business_id' => ['nullable', 'uuid']])['business_id'] ?? null;

        if ($requested !== null) {
            $this->authorizeView($request->user(), $requested);

            return $requested;
        }

        return match (count($visible)) {
            0 => throw new AuthorizationException,
            1 => $visible[0],
            default => throw ValidationException::withMessages(['business_id' => 'Choose a business.']),
        };
    }

    /** Archived rows are shown only to someone who may manage this menu; otherwise the flag is ignored. */
    public function includeArchived(Request $request, string $businessId): bool
    {
        return $request->boolean('include_archived')
            && $this->access->allows($request->user(), 'menu.manage', $businessId);
    }

    /** Tables and columns uniqueCi may build raw SQL for. */
    private const UNIQUE_CI_COLUMNS = [
        'menu_categories' => ['name'],
        'item_variants' => ['name'],
        'modifier_groups' => ['name'],
        'modifier_options' => ['name'],
        'floors' => ['name'],
        'kitchen_stations' => ['name'],
    ];

    /** Validation rule: no other row in the scope has this value, ignoring case. */
    public static function uniqueCi(string $table, string $column, array $scope, ?string $ignoreId = null, bool $activeOnly = false): Closure
    {
        if (! in_array($column, self::UNIQUE_CI_COLUMNS[$table] ?? [], true)) {
            throw new \InvalidArgumentException("uniqueCi is not allowed on {$table}.{$column}.");
        }

        return function (string $attribute, mixed $value, Closure $fail) use ($table, $column, $scope, $ignoreId, $activeOnly) {
            $taken = DB::connection('tenant')->table($table)->where($scope)
                ->whereRaw("lower({$column}) = lower(?)", [(string) $value])
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->when($activeOnly, fn ($q) => $q->whereNull('archived_at'))
                ->exists();

            if ($taken) {
                $fail("The {$column} has already been taken.");
            }
        };
    }

    public static function pageMeta(LengthAwarePaginator $page): array
    {
        return ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()];
    }

    public const MONEY = ['numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'];
}
