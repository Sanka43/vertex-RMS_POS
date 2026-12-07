<?php

use App\Modules\Tables\DiningTable;
use App\Modules\Tables\Floor;

require_once __DIR__.'/Setup.php';

beforeEach(fn () => m3Setup($this));

it('manages floors with archive rules and audit rows', function () {
    $manager = ($this->as)('manager');
    $base = "/branches/{$this->main->id}/floors";

    $list = $manager('GET', $base)->assertOk();
    expect($list->json('meta.total'))->toBe(2);
    expect(collect($list->json('data'))->firstWhere('name', 'Main')['table_count'])->toBe(4);

    $before = ($this->auditCount)();
    $id = $manager('POST', $base, ['name' => 'Rooftop', 'sort_order' => 5])->assertCreated()->assertJsonPath('message', 'Floor created')->json('data.id');
    $manager('PATCH', "{$base}/{$id}", ['name' => 'Roof Top'])->assertOk();
    $manager('POST', "{$base}/{$id}/archive")->assertOk();
    $manager('POST', "{$base}/{$id}/restore")->assertOk();
    expect(($this->auditCount)() - $before)->toBe(4);

    // 422: duplicate live name, floor with tables, table on archived floor.
    $manager('POST', $base, ['name' => 'main'])->assertUnprocessable()->assertJsonValidationErrors('name', 'error.details');
    $main = collect($list->json('data'))->firstWhere('name', 'Main')['id'];
    $manager('POST', "{$base}/{$main}/archive")->assertUnprocessable()->assertJsonPath('error.code', 'floor_has_tables');
    $manager('POST', "{$base}/{$id}/archive")->assertOk();
    $manager('POST', "/branches/{$this->main->id}/tables", ['floor_id' => $id, 'code' => 'R1', 'seats' => 2])
        ->assertUnprocessable()->assertJsonPath('error.code', 'parent_archived');
    // Archived floor's name is free again.
    $manager('POST', $base, ['name' => 'Roof Top'])->assertCreated();
});

it('manages tables, status changes and archive rules', function () {
    $manager = ($this->as)('manager');
    $base = "/branches/{$this->main->id}/tables";
    $floor = collect($manager('GET', "/branches/{$this->main->id}/floors")->json('data'))->firstWhere('name', 'Main')['id'];

    $manager('GET', $base)->assertOk()->assertJsonPath('meta.total', 6)->assertJsonPath('meta.per_page', 50);
    $manager('GET', "{$base}?floor_id={$floor}")->assertOk()->assertJsonPath('meta.total', 4);

    $before = ($this->auditCount)();
    $table = $manager('POST', $base, ['floor_id' => $floor, 'code' => 't9', 'seats' => 4])->assertCreated();
    expect($table->json('data'))->toMatchArray(['code' => 'T9', 'status' => 'available', 'floor_name' => 'Main']);
    $id = $table->json('data.id');
    $manager('PATCH', "{$base}/{$id}", ['seats' => 6])->assertOk()->assertJsonPath('data.seats', 6);
    $manager('PATCH', "{$base}/{$id}/status", ['status' => 'occupied'])->assertOk()->assertJsonPath('data.status', 'occupied');
    $manager('GET', "{$base}?status=occupied")->assertJsonPath('meta.total', 1);
    $manager('POST', "{$base}/{$id}/archive")->assertUnprocessable()->assertJsonPath('error.code', 'table_in_use');
    $manager('PATCH', "{$base}/{$id}/status", ['status' => 'out_of_service'])->assertOk();
    $manager('POST', "{$base}/{$id}/archive")->assertOk();
    $manager('PATCH', "{$base}/{$id}/status", ['status' => 'available'])->assertUnprocessable()->assertJsonPath('error.code', 'parent_archived');
    $manager('POST', "{$base}/{$id}/restore")->assertOk()->assertJsonPath('data.archived_at', null);
    expect(($this->auditCount)() - $before)->toBe(6);

    // 422: duplicate code (case-insensitive), bad seats, bad status, another branch's floor.
    $manager('POST', $base, ['floor_id' => $floor, 'code' => 't1', 'seats' => 2])->assertUnprocessable()->assertJsonValidationErrors('code', 'error.details');
    $manager('POST', $base, ['floor_id' => $floor, 'code' => 'T20', 'seats' => 51])->assertUnprocessable()->assertJsonValidationErrors('seats', 'error.details');
    $manager('PATCH', "{$base}/{$id}/status", ['status' => 'dirty'])->assertUnprocessable()->assertJsonValidationErrors('status', 'error.details');
    $kandyFloor = ($this->in)(fn () => Floor::query()->where('branch_id', $this->kandy->id)->value('id'));
    $manager('POST', $base, ['floor_id' => $kandyFloor, 'code' => 'T21', 'seats' => 2])->assertUnprocessable()->assertJsonValidationErrors('floor_id', 'error.details');
});

it('enforces table scopes for branch managers, cashiers and kitchen', function () {
    $kandy = ($this->as)('kandy.manager');
    $cashier = ($this->as)('cashier');
    $kitchen = ($this->as)('kitchen');
    $mainFloor = ($this->in)(fn () => Floor::query()->where('branch_id', $this->main->id)->value('id'));
    $mainTable = ($this->in)(fn () => DiningTable::query()->where('branch_id', $this->main->id)->value('id'));

    $kandy('POST', "/branches/{$this->kandy->id}/floors", ['name' => 'Upstairs'])->assertCreated();
    $kandy('GET', "/branches/{$this->main->id}/floors")->assertForbidden();
    $kandy('POST', "/branches/{$this->main->id}/floors", ['name' => 'X'])->assertForbidden();
    $kandy('PATCH', "/branches/{$this->main->id}/floors/{$mainFloor}", ['name' => 'X'])->assertForbidden();
    $kandy('PATCH', "/branches/{$this->main->id}/tables/{$mainTable}/status", ['status' => 'reserved'])->assertForbidden();
    // A MAIN table addressed through the KANDY branch is not found.
    $kandy('PATCH', "/branches/{$this->kandy->id}/tables/{$mainTable}", ['seats' => 2])->assertNotFound();

    $cashier('GET', "/branches/{$this->main->id}/tables")->assertOk();
    $cashier('PATCH', "/branches/{$this->main->id}/tables/{$mainTable}/status", ['status' => 'occupied'])->assertForbidden();
    $cashier('POST', "/branches/{$this->main->id}/floors", ['name' => 'X'])->assertForbidden();
    $kitchen('GET', "/branches/{$this->main->id}/tables")->assertForbidden();
});
