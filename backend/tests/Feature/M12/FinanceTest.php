<?php

use App\Modules\Pos\CashDrawer;
use App\Modules\Pos\Shift;
use App\Modules\Users\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/../M8/Setup.php';

/** M12c finance (docs/m12-spec.md decisions 10–14, §c). */
beforeEach(function () {
    m8Setup($this);
    $this->today = CarbonImmutable::now($this->main->timezone)->toDateString();
    $this->shiftOf = fn (string $who) => ($this->in)(fn () => Shift::query()->where('status', 'open')
        ->where('user_id', User::query()->where('email', "{$who}@{$this->tenant->slug}.test")->value('id'))->value('id'));
    $this->closeShifts = function (string $branch = 'main', string $counted = '0') {
        $b = $branch === 'main' ? $this->main : $this->kandy;
        $who = $branch === 'main' ? ['owner', 'manager', 'cashier'] : ['kandy.manager'];
        foreach ($who as $w) {
            $id = ($this->shiftOf)($w);
            if ($id) {
                ($this->req)($w, 'POST', "/branches/{$b->id}/shifts/{$id}/close", ['counted_cash' => $counted])->assertOk();
            }
        }
    };
    $this->category = fn (string $name = 'Gas') => ($this->req)('manager', 'POST', '/finance/expense-categories', ['name' => $name])->assertCreated()->json('data.id');
});

it('reconciles card settlements and cash from cash-up, refusing cash while shifts are open', function () {
    [$o, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)(2)]]);
    ($this->pay)($o['id'], $bill['id'], [['card', $bill['grand_total']]]);
    $rows = collect(($this->req)('manager', 'GET', "{$this->b}/reconciliation?date={$this->today}")->assertOk()->json('data.rows'))->keyBy('method');
    expect($rows['card']['expected'])->toBe($bill['grand_total'])->and($rows['card']['counted'])->toBeNull()->and($rows['cash']['open_shifts'])->toBe(0);

    ($this->req)('manager', 'PUT', "{$this->b}/reconciliation/{$this->today}/card", ['status' => 'reconciled'])->assertUnprocessable();
    $r = ($this->req)('manager', 'PUT', "{$this->b}/reconciliation/{$this->today}/card", ['counted' => '1.00', 'status' => 'reconciled', 'note' => 'Bank slip'])
        ->assertOk()->assertJsonPath('data.status', 'reconciled')->json('data');
    expect($r['variance'])->toBe(bcsub('1.00', $bill['grand_total'], 2));
    ($this->req)('cashier', 'GET', "{$this->b}/reconciliation")->assertForbidden();
    ($this->req)('kandy.manager', 'PUT', "{$this->b}/reconciliation/{$this->today}/card", ['counted' => '1', 'status' => 'open'])->assertForbidden();

    // Cash is reconcilable once every shift of the day is closed; a shift opened today and still open blocks it.
    ($this->req)('manager', 'PUT', "{$this->b}/reconciliation/{$this->today}/cash", ['status' => 'reconciled'])->assertOk()->assertJsonPath('data.status', 'reconciled');
    ($this->req)('manager', 'PUT', "{$this->b}/reconciliation/{$this->today}/cash", ['status' => 'open'])->assertOk();
    ($this->closeShifts)();
    ($this->in)(function () {
        $drawer = CashDrawer::create(['branch_id' => $this->main->id, 'name' => 'Bar till']);
        Shift::create(['branch_id' => $this->main->id, 'cash_drawer_id' => $drawer->id, 'opening_float' => '0.00', 'status' => Shift::OPEN, 'opened_at' => now(),
            'user_id' => User::query()->where('email', "manager@{$this->tenant->slug}.test")->value('id')]);
    });
    expect(collect(($this->req)('manager', 'GET', "{$this->b}/reconciliation?date={$this->today}")->json('data.rows'))->firstWhere('method', 'cash')['open_shifts'])->toBe(1);
    ($this->req)('manager', 'PUT', "{$this->b}/reconciliation/{$this->today}/cash", ['status' => 'reconciled'])->assertStatus(409)->assertJsonPath('error.code', 'open_shifts_exist');
});

it('records expenses with approval over the threshold, petty cash payouts and voids', function () {
    $cat = ($this->category)();
    ($this->req)('manager', 'POST', '/finance/expense-categories', ['name' => 'gas'])->assertStatus(409);
    ($this->req)('manager', 'POST', "{$this->b}/expenses", ['category_id' => $cat, 'description' => 'Gas cylinder', 'amount' => '500', 'payment_source' => 'petty_cash'])
        ->assertStatus(409)->assertJsonPath('error.code', 'petty_cash_insufficient');
    ($this->req)('manager', 'POST', "{$this->b}/petty-cash", ['type' => 'top_up', 'amount' => '5000', 'reason' => 'Float'])->assertCreated()->assertJsonPath('data.balance_after', '5000.00');
    ($this->req)('manager', 'POST', "{$this->b}/petty-cash", ['type' => 'adjust', 'amount' => '-1', 'reason' => 'Count'])->assertCreated();

    $e = ($this->req)('manager', 'POST', "{$this->b}/expenses", ['category_id' => $cat, 'description' => 'Gas cylinder', 'amount' => '500', 'input_vat' => '50', 'payment_source' => 'petty_cash'])
        ->assertCreated()->assertJsonPath('data.status', 'approved')->json('data');
    ($this->req)('manager', 'GET', "{$this->b}/petty-cash")->assertOk()->assertJsonPath('data.balance', '4499.00');

    // Over threshold without expenses.approve: pending. Approval pays out.
    ($this->req)('owner', 'PUT', "{$this->b}/finance/settings", ['expense_approval_threshold' => '100'])->assertOk();
    ($this->in)(fn () => DB::connection('tenant')->table('role_permissions')
        ->where('role_id', DB::connection('tenant')->table('roles')->where('name', 'Manager')->value('id'))
        ->where('permission_id', DB::connection('tenant')->table('permissions')->where('permission_code', 'expenses.approve')->value('id'))->delete());
    $p = ($this->req)('manager', 'POST', "{$this->b}/expenses", ['category_id' => $cat, 'description' => 'Chairs', 'amount' => '1000', 'payment_source' => 'petty_cash'])
        ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data');
    ($this->req)('manager', 'GET', "{$this->b}/petty-cash")->assertJsonPath('data.balance', '4499.00');
    ($this->req)('owner', 'POST', "{$this->b}/expenses/{$p['id']}/decision", ['approve' => true])->assertOk()->assertJsonPath('data.status', 'approved');
    ($this->req)('owner', 'POST', "{$this->b}/expenses/{$p['id']}/decision", ['approve' => true])->assertStatus(409);
    ($this->req)('manager', 'GET', "{$this->b}/petty-cash")->assertJsonPath('data.balance', '3499.00');

    ($this->req)('manager', 'POST', "{$this->b}/expenses/{$e['id']}/void", ['reason' => 'Duplicate'])->assertOk()->assertJsonPath('data.status', 'void');
    ($this->req)('manager', 'GET', "{$this->b}/petty-cash")->assertJsonPath('data.balance', '3999.00');
    ($this->req)('kandy.manager', 'GET', "{$this->b}/expenses")->assertForbidden();
    expect(($this->in)(fn () => DB::connection('tenant')->table('petty_cash_movements')->count()))->toBe(5);
    expect(fn () => ($this->in)(fn () => DB::connection('tenant')->table('petty_cash_movements')->delete()))->toThrow(Exception::class);
});

it('pays a drawer expense out of an open shift so cash-up expects less', function () {
    $cat = ($this->category)();
    $shift = ($this->shiftOf)('manager');
    ($this->req)('manager', 'POST', "{$this->b}/expenses", ['category_id' => $cat, 'description' => 'Ice', 'amount' => '300', 'payment_source' => 'drawer'])->assertUnprocessable();
    $e = ($this->req)('manager', 'POST', "{$this->b}/expenses", ['category_id' => $cat, 'description' => 'Ice', 'amount' => '300', 'payment_source' => 'drawer', 'shift_id' => $shift])
        ->assertCreated()->assertJsonPath('data.shift_id', $shift)->json('data');
    expect(($this->in)(fn () => DB::connection('tenant')->table('cash_movements')->where('shift_id', $shift)->where('type', 'out')->value('amount')))->toBe('300.00');
    ($this->req)('manager', 'POST', "{$this->b}/expenses/{$e['id']}/void", ['reason' => 'Oops'])->assertStatus(409)->assertJsonPath('error.code', 'expense_drawer_final');
});

it('summarises VAT and SSCL from stored tax lines and exports a balanced journal', function () {
    [$o, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(2)]]);
    ($this->pay)($o['id'], $bill['id'], [['cash', $bill['grand_total']]]);
    $sum = ($this->req)('manager', 'GET', "/finance/tax-summary?from={$this->today}&to={$this->today}")->assertOk()->json('data.rows');
    $stored = ($this->in)(fn () => DB::connection('tenant')->table('bill_taxes')->where('bill_id', $bill['id'])->sum('tax_amount'));
    expect(bcadd((string) array_sum(array_map(fn ($r) => (float) $r['tax'], $sum)), '0', 2))->toBe(bcadd((string) $stored, '0', 2));
    ($this->req)('manager', 'GET', "/finance/tax-summary?format=csv&from={$this->today}&to={$this->today}")->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');

    $j = ($this->req)('manager', 'GET', "{$this->b}/finance/journal?date={$this->today}")->assertOk();
    $lines = $j->json('data');
    $dr = array_sum(array_map(fn ($l) => (float) $l['debit'], $lines));
    $cr = array_sum(array_map(fn ($l) => (float) $l['credit'], $lines));
    expect(round($dr, 2))->toBe(round($cr, 2))->and($dr)->toBeGreaterThan(0)->and($j->json('meta.unmapped'))->toContain('payment:cash');

    ($this->req)('manager', 'PUT', '/finance/account-mappings', ['mappings' => [['mapping_key' => 'payment:cash', 'account_code' => '1000', 'account_name' => 'Cash']]])->assertOk();
    ($this->req)('manager', 'PUT', '/finance/account-mappings', ['mappings' => [['mapping_key' => 'bogus', 'account_code' => '1']]])->assertUnprocessable();
    $csv = ($this->req)('manager', 'GET', "{$this->b}/finance/journal?date={$this->today}&format=csv")->assertOk()->getContent();
    expect($csv)->toContain('"payment:cash","1000"');
    ($this->req)('cashier', 'GET', "{$this->b}/finance/journal?date={$this->today}")->assertForbidden();
});

it('closes a day only when shifts are closed, then refuses postings; month close and owner-only reopen', function () {
    $cat = ($this->category)();
    $yesterday = CarbonImmutable::parse($this->today)->subDay()->toDateString();
    ($this->req)('manager', 'POST', "{$this->b}/finance/day-close", ['date' => $yesterday])->assertStatus(409)->assertJsonPath('error.code', 'open_shifts_exist');
    ($this->closeShifts)();
    ($this->req)('manager', 'POST', "{$this->b}/finance/day-close", ['date' => $yesterday])->assertCreated();
    ($this->req)('manager', 'POST', "{$this->b}/finance/day-close", ['date' => $yesterday])->assertStatus(409)->assertJsonPath('error.code', 'day_closed');
    ($this->req)('manager', 'POST', "{$this->b}/expenses", ['business_date' => $yesterday, 'category_id' => $cat, 'description' => 'Late bill', 'amount' => '10', 'payment_source' => 'bank'])
        ->assertStatus(409)->assertJsonPath('error.code', 'period_closed');
    ($this->req)('manager', 'POST', "{$this->b}/finance/day-close", ['date' => CarbonImmutable::parse($this->today)->addDay()->toDateString()])->assertUnprocessable();

    // Month close: current month has not ended; last month has unclosed days.
    ($this->req)('owner', 'POST', '/finance/month-close', ['month' => substr($this->today, 0, 7)])->assertUnprocessable()->assertJsonPath('error.code', 'month_not_ended');

    // Reopen: manager lacks finance.reopen; owner needs a reason.
    ($this->req)('manager', 'POST', "{$this->b}/finance/day-close/{$yesterday}/reopen", ['reason' => 'Late invoice'])->assertForbidden();
    ($this->req)('owner', 'POST', "{$this->b}/finance/day-close/{$yesterday}/reopen", [])->assertUnprocessable();
    ($this->req)('owner', 'POST', "{$this->b}/finance/day-close/{$yesterday}/reopen", ['reason' => 'Late invoice'])->assertOk();
    ($this->req)('manager', 'POST', "{$this->b}/expenses", ['business_date' => $yesterday, 'category_id' => $cat, 'description' => 'Late bill', 'amount' => '10', 'payment_source' => 'bank'])->assertCreated();
    expect(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'finance.day_reopened')->count()))->toBe(1);
});

it('closes a month once every branch-day is closed', function () {
    // Backdate branches so last month is the only one to close.
    $last = CarbonImmutable::parse($this->today)->startOfMonth()->subMonth();
    ($this->in)(fn () => DB::connection('tenant')->table('branches')->where('business_id', $this->biz)->update(['created_at' => $last->addDays(25)->setTime(12, 0)]));
    ($this->closeShifts)('main');
    ($this->closeShifts)('kandy');
    $r = ($this->req)('owner', 'POST', '/finance/month-close', ['month' => $last->format('Y-m')])->assertStatus(409)->assertJsonPath('error.code', 'days_not_closed');
    expect($r->json('error.details.count'))->toBeGreaterThan(0);
    foreach ([$this->main, $this->kandy] as $b) {
        for ($d = $last->addDays(25); $d->lte($last->endOfMonth()); $d = $d->addDay()) {
            ($this->req)('owner', 'POST', "/branches/{$b->id}/finance/day-close", ['date' => $d->toDateString()])->assertCreated();
        }
    }
    ($this->req)('owner', 'POST', '/finance/month-close', ['month' => $last->format('Y-m')])->assertCreated();
    $day = $last->endOfMonth()->toDateString();
    ($this->req)('owner', 'POST', "{$this->b}/finance/day-close/{$day}/reopen", ['reason' => 'Late invoice'])->assertStatus(409)->assertJsonPath('error.code', 'month_closed');
    ($this->req)('owner', 'POST', '/finance/month-close/'.$last->format('Y-m').'/reopen', ['reason' => 'Audit fix'])->assertOk();
    ($this->req)('owner', 'POST', "{$this->b}/finance/day-close/{$day}/reopen", ['reason' => 'Late invoice'])->assertOk();
});

it('stores an expense receipt and serves it only inside the branch', function () {
    Storage::fake('local');
    $cat = ($this->category)();
    ($this->as)('manager');
    $post = fn (array $extra) => $this->withHeaders(['X-Tenant' => $this->tenant->slug, 'Authorization' => 'Bearer '.$this->tokens['manager'], 'Accept' => 'application/json'])
        ->post("/api/v1{$this->b}/expenses", ['category_id' => $cat, 'description' => 'Gas cylinder', 'amount' => '200', 'payment_source' => 'bank'] + $extra);
    $post(['receipt' => UploadedFile::fake()->create('r.exe', 10, 'application/x-msdownload')])->assertUnprocessable();
    app('auth')->forgetGuards();
    $e = $post(['receipt' => UploadedFile::fake()->create('r.pdf', 20, 'application/pdf')])->assertCreated()->assertJsonPath('data.has_receipt', true)->json('data');
    app('auth')->forgetGuards();
    $path = ($this->in)(fn () => DB::connection('tenant')->table('expenses')->where('id', $e['id'])->value('receipt_path'));
    expect($path)->toStartWith("receipts/{$this->tenant->id}/{$this->main->id}/");
    Storage::disk('local')->assertExists($path);

    $res = ($this->req)('manager', 'GET', "{$this->b}/expenses/{$e['id']}/receipt")->assertOk();
    expect($res->headers->get('content-disposition'))->toContain("receipt-{$e['id']}.pdf");
    ($this->req)('kandy.manager', 'GET', "{$this->b}/expenses/{$e['id']}/receipt")->assertForbidden();
    ($this->req)('kandy.manager', 'GET', "/branches/{$this->kandy->id}/expenses/{$e['id']}/receipt")->assertNotFound();
    ($this->req)('cashier', 'GET', "{$this->b}/expenses/{$e['id']}/receipt")->assertForbidden();
    $other = ($this->req)('manager', 'POST', "{$this->b}/expenses", ['category_id' => $cat, 'description' => 'No slip', 'amount' => '5', 'payment_source' => 'bank'])->json('data.id');
    ($this->req)('manager', 'GET', "{$this->b}/expenses/{$other}/receipt")->assertNotFound();
});

it('nets refunds in the VAT summary and books them in the journal', function () {
    [$o, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(2), ($this->teaLine)(1)]]);
    ($this->pay)($o['id'], $bill['id'], [['cash', $bill['grand_total']]]);
    $before = collect(($this->req)('manager', 'GET', "/finance/tax-summary?from={$this->today}&to={$this->today}")->json('data.rows'));
    $refund = ($this->refund)($o['id'], [['bill_line_id' => $bill['lines'][1]['id'], 'quantity' => 1]]);
    $after = collect(($this->req)('manager', 'GET', "/finance/tax-summary?from={$this->today}&to={$this->today}")->json('data.rows'));
    expect($after->sum(fn ($r) => (float) $r['tax']))->toBe($before->sum(fn ($r) => (float) $r['tax']));
    expect($before->sum(fn ($r) => (float) $r['tax']))->toBeGreaterThan(0.0); // demo menu carries VAT/SSCL/service charge
    expect($after->sum(fn ($r) => (float) $r['refunded_tax']))->toBeGreaterThan(0.0)
        ->and(round($after->sum(fn ($r) => (float) $r['net_tax']), 2))->toBe(round($after->sum(fn ($r) => (float) $r['tax'] - (float) $r['refunded_tax']), 2));
    $amount = ($this->in)(fn () => DB::connection('tenant')->table('refunds')->where('order_id', $o['id'])->value('amount'));
    $lines = collect(($this->req)('manager', 'GET', "{$this->b}/finance/journal?date={$this->today}")->assertOk()->json('data'))->keyBy('mapping_key');
    expect($lines['refunds']['debit'])->toBe($amount)
        ->and(bcsub($bill['grand_total'], $amount, 2))->toBe(bcsub($lines['payment:cash']['debit'], $lines['payment:cash']['credit'], 2));
    $csv = ($this->req)('manager', 'GET', "{$this->b}/finance/journal?date={$this->today}&format=csv")->assertOk()->getContent();
    expect($csv)->toContain('"refunds","","Refunds');
    expect($refund)->not->toBeEmpty();
});

it('books a small sales residual to rounding and refuses a journal off by more than the tolerance', function () {
    [$o, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)(2)]]);
    ($this->pay)($o['id'], $bill['id'], [['card', $bill['grand_total']]]);
    // Payments are frozen, so an extra completed payment row (not tied to the bill totals) stands in for a drifted sales posting.
    $bump = fn (string $by) => ($this->in)(fn () => DB::connection('tenant')->table('payments')->insert(DB::connection('tenant')->table('payments')
        ->where('bill_id', $bill['id'])->get()->map(fn ($p) => ['id' => (string) Str::uuid(), 'amount' => $by, 'reference' => 'drift', 'received_at' => now()] + (array) $p)->first()));
    $bump('0.40');
    $lines = collect(($this->req)('manager', 'GET', "{$this->b}/finance/journal?date={$this->today}")->assertOk()->json('data'))->keyBy('mapping_key');
    expect($lines['rounding']['credit'])->toBe('0.40');
    $bump('5.00'); // residual 5.40 > 1.00
    ($this->req)('manager', 'GET', "{$this->b}/finance/journal?date={$this->today}")->assertUnprocessable()->assertJsonPath('error.code', 'export_unbalanced');
    ($this->req)('manager', 'GET', "{$this->b}/finance/journal?date={$this->today}&format=csv")->assertUnprocessable()->assertJsonPath('error.code', 'export_unbalanced');
    config(['rms.finance.rounding_tolerance' => '10.00']);
    ($this->req)('manager', 'GET', "{$this->b}/finance/journal?date={$this->today}")->assertOk();
});

it('shows the expense approval limit on branch list and detail only to finance.close holders', function () {
    ($this->req)('owner', 'PUT', "{$this->b}/finance/settings", ['expense_approval_threshold' => '2500.5'])->assertOk();
    ($this->req)('manager', 'GET', $this->b)->assertOk()->assertJsonPath('data.expense_approval_threshold', '2500.50');
    $list = collect(($this->req)('owner', 'GET', '/branches')->assertOk()->json('data'))->keyBy('id');
    expect($list[$this->main->id]['expense_approval_threshold'])->toBe('2500.50')->and($list[$this->kandy->id]['expense_approval_threshold'])->toBe('10000.00');
    ($this->req)('cashier', 'GET', $this->b)->assertOk()->assertJsonPath('data.expense_approval_threshold', null);
    expect(collect(($this->req)('cashier', 'GET', '/branches')->json('data'))->pluck('expense_approval_threshold')->filter()->all())->toBe([]);
    $kandyList = collect(($this->req)('kandy.manager', 'GET', '/branches')->json('data'))->keyBy('id');
    expect($kandyList[$this->kandy->id]['expense_approval_threshold'])->toBe('10000.00');
});
