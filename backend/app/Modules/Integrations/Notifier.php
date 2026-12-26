<?php

namespace App\Modules\Integrations;

use App\Core\Authorization\PermissionCatalog;
use App\Core\Tenant\TenantManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Notification centre (docs/m14-spec.md "b. Decisions" 2). In-app rows are written at once (per-user read state); email and SMS
 * go on the queue with the tenant id. Preferences are per user and event: in-app on, email and SMS off unless the user turns them on.
 */
class Notifier
{
    public function __construct(private TenantManager $tenants) {}

    /** Notify the users who hold the event's permission for this branch (null branch: tenant-wide grants only). Also fires the matching webhook. */
    public function event(string $event, string $title, string $body, array $data = [], ?string $branchId = null): void
    {
        $permission = Events::NOTIFICATIONS[$event][1];
        $this->send($event, $title, $body, $data, $branchId, $this->holders($permission, $branchId));
        if (isset(Events::WEBHOOK_OF[$event])) {
            app(Webhooks::class)->emit(Events::WEBHOOK_OF[$event], $data + ['branch_id' => $branchId]);
        }
    }

    /** Owners only; $inAppOnly avoids alerting through a failing channel. */
    public function toOwners(string $event, string $title, string $body, array $data = [], bool $inAppOnly = false): void
    {
        $ids = DB::connection('tenant')->table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->join('users as u', 'u.id', '=', 'ur.user_id')
            ->where('r.name', PermissionCatalog::OWNER)->where('r.is_system', true)->where('u.status', 'active')->distinct()->pluck('ur.user_id')->all();
        $this->send($event, $title, $body, $data, null, $ids, $inAppOnly);
    }

    /** @return list<string> active user ids */
    public function holders(string $permission, ?string $branchId): array
    {
        $businessId = $branchId ? DB::connection('tenant')->table('branches')->where('id', $branchId)->value('business_id') : null;

        return DB::connection('tenant')->table('user_roles as ur')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->join('users as u', 'u.id', '=', 'ur.user_id')
            ->where('p.permission_code', $permission)->where('u.status', 'active')
            ->where(fn ($q) => $q->whereNull('ur.business_id')->when($businessId, fn ($q) => $q->orWhere(fn ($q) => $q
                ->where('ur.business_id', $businessId)->where(fn ($q) => $q->whereNull('ur.branch_id')->orWhere('ur.branch_id', $branchId)))))
            ->distinct()->pluck('ur.user_id')->all();
    }

    private function send(string $event, string $title, string $body, array $data, ?string $branchId, array $userIds, bool $inAppOnly = false): void
    {
        if ($userIds === []) {
            return;
        }
        $db = DB::connection('tenant');
        $prefs = $db->table('notification_preferences')->where('event', $event)->whereIn('user_id', $userIds)->get()->keyBy('user_id');
        $rows = [];
        $outbound = [];
        foreach ($userIds as $uid) {
            $p = $prefs[$uid] ?? (object) ['in_app' => true, 'email' => false, 'sms' => false];
            $id = (string) Str::uuid7();
            if ($p->in_app) {
                $rows[] = ['id' => $id, 'user_id' => $uid, 'branch_id' => $branchId, 'event' => $event, 'title' => mb_substr($title, 0, 160),
                    'body' => mb_substr($body, 0, 1000), 'data' => json_encode($data), 'created_at' => now()];
            }
            $channels = $inAppOnly ? [] : array_keys(array_filter(['email' => (bool) $p->email, 'sms' => (bool) $p->sms]));
            if ($channels) {
                $outbound[] = [$uid, $channels];
            }
        }
        if ($rows) {
            $db->table('notifications')->insert($rows);
        }
        $tenantId = $this->tenants->current()->id;
        foreach ($outbound as [$uid, $channels]) {
            SendNotification::dispatch($tenantId, $uid, $channels, $title, $body)->afterCommit();
        }
    }
}
