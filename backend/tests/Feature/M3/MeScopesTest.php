<?php

require_once __DIR__.'/Setup.php';

beforeEach(fn () => m3Setup($this));

it('returns per-permission scopes on /me', function () {
    $codes = ['menu.view', 'menu.manage', 'tables.view', 'tables.manage'];
    $me = fn (string $who) => ($this->as)($who)('GET', '/auth/me')->assertOk();
    $branchCodes = fn ($res, string $code) => collect($res->json('data.scopes')[$code]['branches'])->pluck('branch_code')->sort()->values()->all();

    // Owner: tenant-wide, so every business and branch, with id, name and code.
    $owner = $me('owner');
    expect($owner->json('data.tenant.id'))->toBe($this->tenant->id);
    expect($owner->json('data.tenant.id'))->toMatch('/^[0-9a-f-]{36}$/i');
    expect(array_keys($owner->json('data.scopes')))->toBe($codes);
    $owner->assertJsonStructure(['data' => ['user', 'tenant', 'modules', 'permissions', 'branches',
        'scopes' => ['menu.manage' => ['business_ids', 'branch_ids', 'branches' => [['id', 'business_id', 'name', 'branch_code']]]]]]);
    foreach ($codes as $code) {
        expect($owner->json('data.scopes')[$code]['business_ids'])->toBe([$this->biz]);
        expect($branchCodes($owner, $code))->toBe(['KANDY', 'MAIN']);
    }

    // Kandy manager: tables.manage only at KANDY, no business-level menu.manage.
    $kandy = $me('kandy.manager');
    expect($branchCodes($kandy, 'tables.manage'))->toBe(['KANDY']);
    expect($kandy->json('data.scopes')['tables.manage']['branch_ids'])->toBe([$this->kandy->id]);
    expect($kandy->json('data.scopes')['menu.manage']['business_ids'])->toBe([]);

    // Cashier: view codes only.
    $cashier = $me('cashier');
    expect($cashier->json('data.scopes')['menu.view']['branch_ids'])->not->toBe([]);
    expect($cashier->json('data.scopes')['tables.view']['branch_ids'])->not->toBe([]);
    foreach (['menu.manage', 'tables.manage'] as $code) {
        expect($cashier->json('data.scopes')[$code])->toBe(['business_ids' => [], 'branch_ids' => [], 'branches' => []]);
    }
});
