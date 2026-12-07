<?php

require_once __DIR__.'/Setup.php';

beforeEach(fn () => m3Setup($this));

it('returns a rule violation as 422 with its code', function () {
    $manager = ($this->as)('manager');
    $base = "/branches/{$this->main->id}/floors";
    $main = collect($manager('GET', $base)->json('data'))->firstWhere('name', 'Main')['id'];
    $before = ($this->auditCount)();

    $manager('POST', "{$base}/{$main}/archive")
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'floor_has_tables')
        ->assertJsonStructure(['success', 'message', 'error' => ['code']]);

    // Refused, so nothing was archived or audited.
    expect(($this->auditCount)())->toBe($before);
    expect(collect($manager('GET', $base)->json('data'))->pluck('id'))->toContain($main);
});

it('ignores include_archived for a cashier', function () {
    $manager = ($this->as)('manager');
    $cashier = ($this->as)('cashier');
    $owner = ($this->as)('owner');

    $cat = $owner('POST', '/menu-categories', ['business_id' => $this->biz, 'name' => 'Old Specials'])->assertCreated()->json('data.id');
    $owner('POST', "/menu-categories/{$cat}/archive")->assertOk();
    $floors = "/branches/{$this->main->id}/floors";
    $floor = $manager('POST', $floors, ['name' => 'Closed Wing'])->assertCreated()->json('data.id');
    $manager('POST', "{$floors}/{$floor}/archive")->assertOk();

    $ids = fn ($res) => collect($res->assertOk()->json('data'))->pluck('id');

    expect($ids($cashier('GET', "/menu-categories?business_id={$this->biz}&include_archived=1")))->not->toContain($cat);
    expect($ids($cashier('GET', "{$floors}?include_archived=1")))->not->toContain($floor);

    // Someone who can manage still gets archived rows when asking for them.
    expect($ids($owner('GET', "/menu-categories?business_id={$this->biz}&include_archived=1&per_page=100")))->toContain($cat);
    expect($ids($manager('GET', "{$floors}?include_archived=1")))->toContain($floor);
});
