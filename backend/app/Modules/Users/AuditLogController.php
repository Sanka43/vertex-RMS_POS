<?php

namespace App\Modules\Users;

use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuditLogController
{
    public function __invoke(Request $request, Access $access): JsonResponse
    {
        $actor = $request->user();
        $filters = $request->validate(['branch_id' => ['nullable', 'uuid'], 'entity_type' => ['nullable', 'string', 'max:60']]);
        $query = DB::connection('tenant')->table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id');

        // Tenant-wide events (no branch) are visible only with a tenant-wide grant.
        if (! $access->allows($actor, 'audit.view')) {
            $query->whereIn('a.branch_id', $access->branchIds($actor, 'audit.view'));
        }

        $page = $query
            ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('a.branch_id', $id))
            ->when($filters['entity_type'] ?? null, fn ($q, $type) => $q->where('a.entity_type', $type))
            ->orderByDesc('a.created_at')->orderByDesc('a.id')
            ->paginate(50, ['a.id', 'a.action', 'a.entity_type', 'a.entity_id', 'a.branch_id', 'a.old_values', 'a.new_values', 'a.created_at', 'u.name as user_name']);

        return ApiResponse::ok($page->items(), meta: ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()]);
    }
}
