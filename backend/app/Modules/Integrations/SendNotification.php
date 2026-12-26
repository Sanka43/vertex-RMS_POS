<?php

namespace App\Modules\Integrations;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Email / SMS for one user (decision 2). Carries the tenant id; connects to that tenant before reading anything. */
class SendNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $tenantId, public string $userId, public array $channels, public string $title, public string $body) {}

    public function handle(TenantManager $tenants, SmsDriver $sms): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if (! $tenant) {
            return;
        }
        $tenants->run($tenant, function () use ($sms) {
            $user = DB::connection('tenant')->table('users')->where('id', $this->userId)->where('status', 'active')->first();
            if (! $user) {
                return;
            }
            if (in_array('email', $this->channels, true) && $user->email) {
                try {
                    Mail::raw($this->body, fn ($m) => $m->to($user->email)->subject($this->title));
                    IntegrationLog::record('email', 'mail', 'notification', true);
                } catch (Throwable $e) {
                    IntegrationLog::record('email', 'mail', 'notification', false, class_basename($e));
                }
            }
            if (in_array('sms', $this->channels, true) && $user->phone) {
                $ok = $sms->send($user->phone, $this->title.': '.$this->body);
                if (! $ok) {
                    IntegrationLog::record('sms', config('rms.sms_driver', 'log'), 'notification', false, 'Rejected by driver');
                }
            }
        });
    }
}
