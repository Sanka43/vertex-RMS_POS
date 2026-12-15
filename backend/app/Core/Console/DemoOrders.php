<?php

namespace App\Core\Console;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Menu\ItemVariant;
use App\Modules\Pos\Order;
use App\Modules\Tables\DiningTable;
use App\Modules\Users\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Local-only: a paid dine-in order, an open takeaway order and a takeaway sent to the kitchen (one live KDS ticket)
 * on the demo tenant's MAIN branch, for the POS and KDS click-through.
 * Goes through the real API (as the demo cashier) so totals, taxes, audit and table status are what the app produces.
 * Idempotent: each order is recognised by its note and created only once.
 */
class DemoOrders extends Command
{
    protected $signature = 'rms:demo-orders {--slug=demo}';

    protected $description = 'Add sample POS orders to the demo tenant (local only)';

    private const PAID = 'Demo: paid dine-in';

    private const OPEN = 'Demo: open takeaway';

    private const KDS = 'Demo: sent to kitchen';

    public function handle(TenantManager $tenants): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error('rms:demo-orders only runs in local or testing.');

            return self::FAILURE;
        }
        $slug = $this->option('slug');
        $tenant = Tenant::query()->where('slug', $slug)->first();
        if (! $tenant) {
            $this->error("No tenant {$slug}. Run rms:demo first.");

            return self::FAILURE;
        }

        $ctx = $tenants->run($tenant, function () use ($slug) {
            $main = Branch::query()->where('branch_code', 'MAIN')->firstOrFail();
            $cashier = User::query()->where('email', "cashier@{$slug}.test")->firstOrFail();
            $variant = fn (string $sku) => ItemVariant::query()->where('name', 'Regular')
                ->whereHas('item', fn ($q) => $q->where('sku', $sku))->value('id');
            $have = fn (string $note) => Order::query()->where('branch_id', $main->id)->where('note', $note)->whereNot('status', 'cancelled')->exists();

            return [
                'branch' => $main->id, 'kottu' => $variant('KOT-CHK'), 'tea' => $variant('BEV-TEA'), 'lime' => $variant('BEV-LIME'),
                'mods' => ItemVariant::query()->find($variant('KOT-CHK'))?->item?->modifierGroups
                    ->flatMap(fn ($g) => $g->options->where('is_active', true)->take($g->min_select))->pluck('id')->all() ?? [],
                'table' => DiningTable::query()->where('branch_id', $main->id)->whereNull('archived_at')->where('status', 'available')->orderBy('code')->value('id'),
                'paid' => $have(self::PAID), 'open' => $have(self::OPEN), 'kds' => $have(self::KDS),
                'token' => $cashier->createToken('demo-orders')->plainTextToken,
                'tokenUser' => $cashier,
            ];
        });

        try {
            $b = "/api/v1/branches/{$ctx['branch']}";
            $call = fn (string $m, string $u, array $body) => $this->api($slug, $ctx['token'], $m, $b.$u, $body);
            $kottu = ['item_variant_id' => $ctx['kottu'], 'quantity' => 2, 'modifier_option_ids' => $ctx['mods']];
            $tea = ['item_variant_id' => $ctx['tea'], 'quantity' => 2];

            if ($ctx['paid']) {
                $this->line('Paid dine-in demo order already present.');
            } elseif (! $ctx['table']) {
                $this->warn('No available table on MAIN; skipped the dine-in order.');
            } else {
                $o = $call('POST', '/orders', ['order_type' => 'dine_in', 'table_id' => $ctx['table'], 'guest_count' => 2, 'note' => self::PAID, 'lines' => [$kottu, $tea]]);
                $bill = $call('POST', "/orders/{$o['id']}/bill", ['version' => $o['version']]);
                $call('POST', "/bills/{$bill['id']}/payments", ['version' => $o['version'] + 1, 'payments' => [['method' => 'cash', 'amount' => $bill['grand_total'],
                    'tendered' => (string) (ceil((float) $bill['grand_total'] / 1000) * 1000)]]]);
                $this->info("Created {$o['order_number']} (paid dine-in, {$bill['grand_total']} LKR).");
            }

            if ($ctx['open']) {
                $this->line('Open takeaway demo order already present.');
            } else {
                $o = $call('POST', '/orders', ['order_type' => 'takeaway', 'customer_name' => 'Sunil', 'note' => self::OPEN, 'lines' => [$kottu, ['item_variant_id' => $ctx['tea'], 'quantity' => 1]]]);
                $this->info("Created {$o['order_number']} (open takeaway).");
            }

            if ($ctx['kds']) {
                $this->line('Kitchen demo order already present.');
            } else {
                $o = $call('POST', '/orders', ['order_type' => 'takeaway', 'customer_name' => 'Kamala', 'note' => self::KDS,
                    'lines' => [$kottu + ['note' => 'Less spicy'], ['item_variant_id' => $ctx['lime'], 'quantity' => 1], ['item_variant_id' => $ctx['tea'], 'quantity' => 1]]]);
                $sent = $call('POST', "/orders/{$o['id']}/send", ['version' => $o['version'], 'priority' => 'rush']);
                $this->info("Created {$o['order_number']} and sent it to the kitchen (ticket #{$sent['ticket_number']}, ".count($sent['tickets']).' station ticket(s)).');
            }
        } finally {
            $tenants->run($tenant, fn () => $ctx['tokenUser']->tokens()->where('name', 'demo-orders')->delete());
        }

        return self::SUCCESS;
    }

    private function api(string $slug, string $token, string $method, string $uri, array $body): array
    {
        $request = Request::create($uri, $method, [], [], [], [
            'HTTP_X_TENANT' => $slug, 'HTTP_AUTHORIZATION' => "Bearer {$token}",
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        ], json_encode($body));
        app('auth')->forgetGuards();
        $response = app(Kernel::class)->handle($request);
        $json = json_decode($response->getContent(), true);
        if ($response->getStatusCode() >= 300) {
            throw new RuntimeException("{$method} {$uri} failed ({$response->getStatusCode()}): ".$response->getContent());
        }

        return $json['data'];
    }
}
