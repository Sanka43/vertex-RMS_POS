<?php

namespace App\Core\Platform;

use App\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Read-only plans/modules and the platform audit log, docs/m8-spec.md "Endpoints (platform)". */
class PlatformCatalogController
{
    public function plans(): JsonResponse
    {
        $db = DB::connection('control');
        $modules = $db->table('plan_modules as pm')->join('platform_modules as m', 'm.id', '=', 'pm.module_id')
            ->where('pm.included', true)->orderBy('m.code')->get(['pm.plan_id', 'm.code'])->groupBy('plan_id');

        $plans = $db->table('subscription_plans')->orderBy('base_price')->orderBy('code')
            ->get(['id', 'code', 'name', 'billing_cycle', 'base_price', 'currency', 'status'])
            ->map(fn ($p) => (array) $p + ['modules' => ($modules[$p->id] ?? collect())->pluck('code')->values()->all()]);

        return ApiResponse::ok($plans);
    }

    public function modules(): JsonResponse
    {
        $db = DB::connection('control');
        $deps = $db->table('module_dependencies as d')->join('platform_modules as r', 'r.id', '=', 'd.required_module_id')
            ->orderBy('r.code')->get(['d.module_id', 'r.code'])->groupBy('module_id');

        return ApiResponse::ok($db->table('platform_modules')->orderBy('code')->get(['id', 'code', 'name', 'description', 'version', 'status'])
            ->map(fn ($m) => (array) $m + ['requires' => ($deps[$m->id] ?? collect())->pluck('code')->values()->all()]));
    }

    public function audit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tenant_id' => ['nullable', 'uuid'],
            'action' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $page = DB::connection('control')->table('platform_audit_logs as a')->leftJoin('platform_users as u', 'u.id', '=', 'a.user_id')
            ->when($data['tenant_id'] ?? null, fn ($q, $id) => $q->where('a.entity_type', 'tenant')->where('a.entity_id', $id))
            ->when($data['action'] ?? null, fn ($q, $a) => $q->where('a.action', $a))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('a.created_at', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('a.created_at', '<', now()->parse($d)->addDay()->toDateString()))
            ->orderByDesc('a.created_at')->orderByDesc('a.id')
            ->paginate(50, ['a.id', 'a.action', 'a.entity_type', 'a.entity_id', 'a.metadata', 'u.name as user_name', 'a.created_at']);

        return ApiResponse::ok($page->items(), meta: ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()]);
    }
}
