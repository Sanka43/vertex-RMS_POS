<?php

use App\Modules\Reports\Csv;
use Carbon\CarbonImmutable;

require_once __DIR__.'/../M8/Setup.php';

/** docs/m9-spec.md area 5: CSV times in the branch's own time with the offset, and branch names in the filter row. */
beforeEach(function () {
    m8Setup($this);
    // 19:00 UTC is 00:30 the next day in Colombo, so a UTC time would show the wrong date.
    $base = CarbonImmutable::now('UTC')->addDays(3)->startOfDay();
    $this->travelTo($base->setTime(19, 0));
    $this->tokens = [];
    $this->local = $base->addDay()->format('Y-m-d');

    [$order, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)(2)]]);
    $p = ($this->pay)($order['id'], $bill['id'], [['card', '10.00']]);
    ($this->req)('manager', 'POST', "{$this->b}/payments/{$p['payments'][0]['id']}/void", ['reason' => 'Wrong card'])->assertOk();
    ($this->pay)($order['id'], $bill['id'], [['cash', $bill['grand_total']]]);
    ($this->refund)($order['id'], [['bill_line_id' => $bill['lines'][0]['id'], 'quantity' => 1]]);
    $this->q = ['from' => $this->local, 'to' => $this->local, 'branch_ids' => [$this->main->id]];
    $this->csv = function (string $name) {
        $body = ($this->report)('owner', $name, $this->q + ['format' => 'csv'])->assertOk()->getContent();

        return array_map(fn ($l) => str_getcsv($l, escape: ''), explode("\r\n", trim(substr($body, 3))));
    };
});

it('writes voids and refunds in branch-local time with the offset', function () {
    [, $head, $refund, $payment] = ($this->csv)('voids-refunds');
    expect(array_combine($head, $refund))->toMatchArray(['section' => 'refund', 'at' => "{$this->local} 00:30 +05:30"])
        ->and(array_combine($head, $payment))->toMatchArray(['section' => 'voided_payment', 'at' => "{$this->local} 00:30 +05:30"])
        ->and($head)->not->toContain('timezone');

    // The JSON stays an exact instant for the screen.
    $rows = ($this->report)('owner', 'voids-refunds', $this->q)->assertOk()->json('data.rows');
    expect($rows)->toHaveCount(2)->and($rows[0])->not->toHaveKey('timezone')
        ->and(CarbonImmutable::parse($rows[0]['at'])->equalTo(now()))->toBeTrue();
});

it('uses the timezone of the branch', function () {
    ($this->in)(fn () => $this->main->forceFill(['timezone' => 'Asia/Dubai'])->save());
    $this->q['from'] = CarbonImmutable::parse($this->local)->subDay()->format('Y-m-d');
    [, $head, $refund] = ($this->csv)('voids-refunds');
    expect(array_combine($head, $refund)['at'])->toBe("{$this->q['from']} 23:00 +04:00");
});

it('leaves no raw timestamp in any report CSV', function (string $name) {
    $body = ($this->report)('owner', $name, $this->q + ['format' => 'csv'])->assertOk()->getContent();
    expect($body)->not->toMatch('/\d{2}:\d{2}:\d{2}/');
})->with(['sales-summary', 'sales-by-item', 'sales-by-category', 'sales-by-hour', 'payments', 'tax', 'voids-refunds', 'cashiers']);

it('shows branch names in the filter row, escaped like every other cell', function () {
    ($this->in)(fn () => $this->main->forceFill(['name' => '=Main "A", Kandy'])->save());
    $raw = ($this->report)('owner', 'payments', $this->q + ['format' => 'csv'])->assertOk()->getContent();
    expect(strtok($raw, "\r\n"))->toBe("\u{FEFF}\"Filters\",\"from {$this->local}\",\"to {$this->local}\",\"branches =Main \"\"A\"\", Kandy\"");
    expect(strtok(Csv::body(['from' => 'a', 'to' => 'b', 'branches' => ['One', 'Two']], []), "\r\n"))->toEndWith('"branches One, Two"');

    expect(($this->report)('owner', 'payments', $this->q)->json('meta.filters.branch_ids'))->toBe([$this->main->id]);
});
