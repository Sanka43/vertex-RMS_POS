<?php

namespace App\Core\Platform;

use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Core\Licensing\Entitlements;
use App\Core\Licensing\SubscriptionService;
use App\Core\Tenant\InvalidTenantTransition;
use App\Core\Tenant\ProvisioningFailed;
use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use App\Core\Tenant\TenantProvisioner;
use App\Core\Tenant\TenantStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Platform tenant console, docs/m8-spec.md "Endpoints (platform)" and decisions 12–14.
 * Never returns DB host, database name or credentials.
 */
class PlatformTenantController
{
    private const SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(TenantStatus::class)],
        ]);

        $page = $this->listQuery()
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('t.status', $s))
            ->when($data['q'] ?? null, function ($q, $term) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
                $q->where(fn ($w) => $w->where('t.name', 'ilike', $like)->orWhere('t.slug', 'ilike', $like)->orWhere('t.tenant_code', 'ilike', $like));
            })
            ->orderByDesc('t.created_at')->orderBy('t.id')
            ->paginate(25);

        return ApiResponse::ok($page->items(), meta: ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()]);
    }

    public function show(Request $request, string $tenant, Entitlements $entitlements, TenantManager $manager): JsonResponse
    {
        $model = Tenant::query()->findOrFail($tenant);
        $db = DB::connection('control');
        $row = $this->listQuery()->where('t.id', $model->id)->first();

        $data = (array) $row + [
            'subscription' => $db->table('tenant_subscriptions as s')->join('subscription_plans as p', 'p.id', '=', 's.plan_id')
                ->where('s.tenant_id', $model->id)->whereIn('s.status', ['active', 'trialing'])->orderByDesc('s.created_at')
                ->first(['p.code as plan_code', 'p.name as plan_name', 's.status', 's.start_date', 's.end_date', 's.trial_ends_at']),
            'module_licenses' => $db->table('tenant_module_licenses as l')->join('platform_modules as m', 'm.id', '=', 'l.module_id')
                ->where('l.tenant_id', $model->id)->orderBy('m.code')->get(['m.code', 'l.status', 'l.starts_at', 'l.expires_at']),
            'modules' => $entitlements->for($model),
            'status_history' => $db->table('tenant_status_history as h')->leftJoin('platform_users as u', 'u.id', '=', 'h.changed_by')
                ->where('h.tenant_id', $model->id)->orderByDesc('h.created_at')
                ->get(['h.old_status', 'h.new_status', 'h.reason', 'u.name as changed_by', 'h.created_at']),
            'audit' => $this->auditFor($model->id)->limit(20)->get(),
            'provisioning' => $this->provisioning($model),
            'owner_command' => "php artisan rms:tenant:owner {$model->slug} <owner-email>",
        ];

        if ($request->boolean('stats') && $model->status === TenantStatus::Active) {
            $data['stats'] = Cache::remember("platform:tenant-stats:{$model->id}", 300, fn () => $manager->run($model, function () {
                $t = DB::connection('tenant');

                return [
                    'businesses' => $t->table('businesses')->count(),
                    'branches' => $t->table('branches')->count(),
                    'users' => $t->table('users')->count(),
                    'orders_30d' => $t->table('orders')->where('created_at', '>=', now()->subDays(30))->count(),
                ];
            }));
        }

        return ApiResponse::ok($data);
    }

    public function store(Request $request, TenantProvisioner $provisioner): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'min:2', 'max:60', 'regex:'.self::SLUG],
            'plan_code' => ['required', 'string', Rule::exists('control.subscription_plans', 'code')->where('status', 'active')],
            'owner_name' => ['required', 'string', 'max:255'],
            'owner_email' => ['required', 'email', 'max:255'],
        ]);
        $slug = $data['slug'] ?? Str::slug($data['name']);

        if (! preg_match(self::SLUG, $slug) || strlen($slug) > 60) {
            throw new RuleViolation('invalid_slug', 'Choose a slug with lowercase letters, numbers and dashes.');
        }
        if (Tenant::query()->where('slug', $slug)->exists()) {
            throw new RuleViolation('tenant_slug_taken', 'Another tenant already uses this slug.', 409);
        }

        $user = $request->user('platform');
        $tenant = $provisioner->register($data['name'], $slug, $data['plan_code']);
        $ownerCommand = "php artisan rms:tenant:owner {$tenant->slug} ".Str::lower($data['owner_email']);
        $audit = ['plan_code' => $data['plan_code'], 'owner_name' => $data['owner_name'], 'owner_email' => Str::lower($data['owner_email'])];

        // Provisioning is synchronous (decision 14): ProvisioningJob is a progress row, not a queued job.
        set_time_limit(120);
        try {
            $provisioner->provision($tenant);
        } catch (ProvisioningFailed) {
            $step = $tenant->provisioning()->value('step');
            PlatformAudit::record($user, 'tenant.create_failed', 'tenant', $tenant->id, $audit + ['step' => $step]);

            return ApiResponse::error('provisioning_failed', "Provisioning failed at step '{$step}'. Retry with: php artisan rms:tenant:provision {$tenant->slug}", 422,
                ['tenant_id' => $tenant->id, 'step' => $step]);
        }

        PlatformAudit::record($user, 'tenant.create', 'tenant', $tenant->id, $audit);
        $row = (array) $this->listQuery()->where('t.id', $tenant->id)->first();

        return ApiResponse::ok($row + ['owner_command' => $ownerCommand], 'Tenant created', 201);
    }

    public function status(Request $request, string $tenant): JsonResponse
    {
        $model = Tenant::query()->findOrFail($tenant);
        $data = $request->validate([
            'status' => ['required', Rule::in(['active', 'suspended', 'cancelled'])],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $old = $model->status->value;
        $user = $request->user('platform');

        try {
            $model->transitionTo(TenantStatus::from($data['status']), $data['reason'], $user->id);
        } catch (InvalidTenantTransition $e) {
            throw new RuleViolation('invalid_transition', $e->getMessage());
        }

        PlatformAudit::record($user, 'tenant.status', 'tenant', $model->id, ['old' => $old, 'new' => $data['status'], 'reason' => $data['reason']]);

        return ApiResponse::ok((array) $this->listQuery()->where('t.id', $model->id)->first(), 'Status changed');
    }

    public function plan(Request $request, string $tenant, SubscriptionService $subscriptions, TenantProvisioner $provisioner): JsonResponse
    {
        $model = Tenant::query()->findOrFail($tenant);
        $data = $request->validate([
            'plan_code' => ['required', 'string', Rule::exists('control.subscription_plans', 'code')->where('status', 'active')],
        ]);

        if (! in_array($model->status, [TenantStatus::Active, TenantStatus::Suspended], true)) {
            throw new RuleViolation('tenant_not_ready', 'Only active or suspended tenants can change plan.');
        }

        $old = $this->listQuery()->where('t.id', $model->id)->first()?->plan_code; // not value(): it returns the first selected column (the id)
        $subscriptions->subscribe($model, $data['plan_code']);
        // Audited before migrating: the plan has already changed even if the migration then fails.
        PlatformAudit::record($request->user('platform'), 'tenant.plan', 'tenant', $model->id, ['old' => $old, 'new' => $data['plan_code']]);
        // Same code as rms:tenant:migrate {slug}; synchronous, no queue.
        $provisioner->migrate($model);

        return ApiResponse::ok((array) $this->listQuery()->where('t.id', $model->id)->first(), 'Plan changed');
    }

    public function modules(Request $request, string $tenant): JsonResponse
    {
        $model = Tenant::query()->findOrFail($tenant);
        $data = $request->validate([
            'modules' => ['required', 'array', 'min:1', 'max:50'],
            'modules.*.code' => ['required', 'string', 'distinct', Rule::exists('control.platform_modules', 'code')],
            'modules.*.enabled' => ['required', 'boolean'],
            'modules.*.expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        $db = DB::connection('control');
        $moduleIds = $db->table('platform_modules')->pluck('id', 'code');

        $db->transaction(function () use ($db, $model, $data, $moduleIds, $request) {
            $before = $this->licensedCodes($model->id);

            foreach ($data['modules'] as $m) {
                $db->table('tenant_module_licenses')->updateOrInsert(
                    ['tenant_id' => $model->id, 'module_id' => $moduleIds[$m['code']]],
                    ['status' => $m['enabled'] ? 'active' : 'inactive', 'expires_at' => $m['expires_at'] ?? null, 'updated_at' => now()]
                        + ($db->table('tenant_module_licenses')->where(['tenant_id' => $model->id, 'module_id' => $moduleIds[$m['code']]])->exists()
                            ? [] : ['id' => (string) Str::uuid7(), 'starts_at' => now(), 'created_at' => now()]),
                );
            }

            // Every module the tenant now holds (plan or add-on) must have its dependencies held too.
            $held = array_unique([...$this->planCodes($model->id), ...$this->licensedCodes($model->id)]);
            $missing = $db->table('module_dependencies as d')
                ->join('platform_modules as m', 'm.id', '=', 'd.module_id')
                ->join('platform_modules as r', 'r.id', '=', 'd.required_module_id')
                ->whereIn('m.code', $held)->whereNotIn('r.code', $held)
                ->get(['m.code as module', 'r.code as requires']);

            if ($missing->isNotEmpty()) {
                throw new RuleViolation('module_dependency_missing', 'A module needs another module that the tenant does not have.', 422, ['missing' => $missing->all()]);
            }

            PlatformAudit::record($request->user('platform'), 'tenant.modules', 'tenant', $model->id, ['old' => $before, 'new' => $this->licensedCodes($model->id), 'changes' => $data['modules']]);
        });

        return $this->show(new Request, $model->id, app(Entitlements::class), app(TenantManager::class));
    }

    /** The stored error is a raw database message (host, database and role names), so only a pointer to it is returned. */
    private function provisioning(Tenant $tenant): ?object
    {
        $job = DB::connection('control')->table('tenant_provisioning_jobs')->where('tenant_id', $tenant->id)
            ->first(['plan_code', 'status', 'step', 'error_message', 'completed_at']);
        if ($job?->error_message) {
            $job->error_message = "Setup stopped at step '{$job->step}'. To retry and see the error, run on the server: php artisan rms:tenant:provision {$tenant->slug}";
        }

        return $job;
    }

    /** One row per tenant: no credentials, host or database name. */
    private function listQuery(): Builder
    {
        $db = DB::connection('control');

        return $db->table('tenants as t')
            ->leftJoin('tenant_provisioning_jobs as j', 'j.tenant_id', '=', 't.id')
            ->select([
                't.id', 't.tenant_code as code', 't.name', 't.slug', 't.status', 't.created_at',
                'j.status as provisioning_status', 'j.step as provisioning_step',
            ])
            ->selectSub(fn ($q) => $q->from('tenant_subscriptions as s')->join('subscription_plans as p', 'p.id', '=', 's.plan_id')
                ->whereColumn('s.tenant_id', 't.id')->whereIn('s.status', ['active', 'trialing'])->orderByDesc('s.created_at')->limit(1)->select('p.code'), 'plan_code')
            ->selectSub(fn ($q) => $q->from('tenant_domains as d')->whereColumn('d.tenant_id', 't.id')->where('d.is_primary', true)->limit(1)->select('d.domain'), 'primary_domain');
    }

    private function auditFor(string $tenantId): Builder
    {
        return DB::connection('control')->table('platform_audit_logs as a')->leftJoin('platform_users as u', 'u.id', '=', 'a.user_id')
            ->where('a.entity_type', 'tenant')->where('a.entity_id', $tenantId)->orderByDesc('a.created_at')
            ->select(['a.id', 'a.action', 'a.metadata', 'u.name as user_name', 'a.created_at']);
    }

    /** @return list<string> */
    private function planCodes(string $tenantId): array
    {
        return DB::connection('control')->table('tenant_subscriptions as s')->join('plan_modules as pm', 'pm.plan_id', '=', 's.plan_id')
            ->join('platform_modules as m', 'm.id', '=', 'pm.module_id')
            ->where('s.tenant_id', $tenantId)->whereIn('s.status', ['active', 'trialing'])->where('pm.included', true)->pluck('m.code')->all();
    }

    /** @return list<string> */
    private function licensedCodes(string $tenantId): array
    {
        return DB::connection('control')->table('tenant_module_licenses as l')->join('platform_modules as m', 'm.id', '=', 'l.module_id')
            ->where('l.tenant_id', $tenantId)->where('l.status', 'active')
            ->where(fn ($q) => $q->whereNull('l.expires_at')->orWhere('l.expires_at', '>', now()))
            ->orderBy('m.code')->pluck('m.code')->all();
    }
}
