<?php

use App\Modules\Tables\DiningTable;
use App\Modules\Tables\Floor;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../M4/Setup.php';

/** M10c c5 floor plan layout (docs/m10c-spec.md §c5). */
beforeEach(function () {
    m4Setup($this);
    $this->floor = ($this->in)(fn () => DiningTable::query()->find($this->ids['T1'])->floor_id);
    // T1-T3 share a floor in the demo; keep the test independent of that.
    ($this->in)(fn () => DiningTable::query()->whereIn('id', [$this->ids['T2'], $this->ids['T3']])->update(['floor_id' => $this->floor]));
    $this->url = "/branches/{$this->main->id}/floors/{$this->floor}/layout";
    $this->box = fn (string $t, int $x, int $y, int $w = 4, int $h = 4, int $rot = 0, string $shape = 'rect') => ['id' => $this->ids[$t], 'pos_x' => $x, 'pos_y' => $y, 'width' => $w, 'height' => $h, 'shape' => $shape, 'rotation' => $rot];
    $this->save = fn (array $tables, string $who = 'manager') => ($this->req)($who, 'PUT', $this->url, ['tables' => $tables]);
    $this->row = fn (string $t) => ($this->in)(fn () => DiningTable::query()->find($this->ids[$t]));
});

it('saves a layout, returns layout fields and writes one audit entry', function () {
    $res = ($this->save)([($this->box)('T1', 0, 0, 6, 4, 0, 'round'), ($this->box)('T2', 10, 0, 4, 8, 90)])->assertOk();
    $t1 = collect($res->json('data'))->firstWhere('code', 'T1');
    expect($t1)->toMatchArray(['pos_x' => 0, 'pos_y' => 0, 'width' => 6, 'height' => 4, 'shape' => 'round', 'rotation' => 0])
        ->and(($this->row)('T2')->rotation)->toBe(90)
        ->and(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'floor.layout_updated')->count()))->toBe(1);

    $list = ($this->req)('manager', 'GET', "/branches/{$this->main->id}/tables")->assertOk()->json('data');
    expect(collect($list)->firstWhere('code', 'T2')['width'])->toBe(4);
    app('auth')->forgetGuards();
    $pos = collect(($this->req)('manager', 'GET', "/branches/{$this->main->id}/pos/tables")->assertOk()->json('data'))
        ->pluck('tables')->flatten(1)->keyBy('code');
    expect($pos['T2'])->toMatchArray(['pos_x' => 10, 'pos_y' => 0, 'width' => 4, 'height' => 8, 'shape' => 'rect', 'rotation' => 90])
        ->and($pos['T3'])->toMatchArray(['pos_x' => null, 'width' => null, 'shape' => 'rect', 'rotation' => 0]);
});

it('leaves unsent and unplaced tables null', function () {
    ($this->save)([($this->box)('T1', 0, 0)])->assertOk();
    expect(($this->row)('T3')->pos_x)->toBeNull()->and(($this->row)('T3')->shape)->toBe('rect');

    $res = ($this->save)([['id' => $this->ids['T1'], 'pos_x' => null, 'pos_y' => null, 'width' => null, 'height' => null, 'shape' => 'rect', 'rotation' => 0]])->assertOk();
    expect(collect($res->json('data'))->firstWhere('code', 'T1')['pos_x'])->toBeNull();
});

it('refuses a table on another floor or branch (all or nothing)', function () {
    $other = ($this->in)(function () {
        $f = Floor::create(['branch_id' => $this->main->id, 'name' => 'Rooftop']);
        DiningTable::query()->whereKey($this->ids['T3'])->update(['floor_id' => $f->id]);

        return $f;
    });
    ($this->save)([($this->box)('T1', 0, 0), ($this->box)('T3', 20, 20)])->assertStatus(422)->assertJsonPath('error.code', 'table_not_on_floor');
    ($this->save)([($this->box)('K1', 0, 0)])->assertStatus(422)->assertJsonPath('error.code', 'table_not_on_floor');
    expect(($this->row)('T1')->pos_x)->toBeNull()->and($other->id)->not->toBe($this->floor);

    ($this->req)('kandy.manager', 'PUT', $this->url, ['tables' => [($this->box)('T1', 0, 0)]])->assertStatus(403);
});

it('refuses overlap, including rotated boxes and already placed tables', function () {
    ($this->save)([($this->box)('T1', 0, 0), ($this->box)('T2', 3, 3)])->assertStatus(422)->assertJsonPath('error.code', 'layout_overlap');
    ($this->save)([($this->box)('T1', 0, 0, 4, 4)])->assertOk();
    // Touching edges is fine; a 2x10 rotated to 10x2 at x=0..10 hits T1.
    ($this->save)([($this->box)('T2', 4, 0)])->assertOk();
    ($this->save)([($this->box)('T3', 0, 3, 2, 10, 90)])->assertStatus(422)->assertJsonPath('error.code', 'layout_overlap');
    expect(($this->row)('T3')->pos_x)->toBeNull();
});

it('refuses out of bounds and bad sizes', function () {
    ($this->save)([($this->box)('T1', 98, 0, 4, 4)])->assertStatus(422)->assertJsonPath('error.code', 'layout_out_of_bounds');
    ($this->save)([($this->box)('T1', 0, 95, 2, 10, 90)])->assertOk(); // rotated: 10 wide, 2 high
    ($this->save)([($this->box)('T1', 0, 0, 1, 4)])->assertStatus(422)->assertJsonPath('error.code', 'layout_out_of_bounds');
    ($this->save)([($this->box)('T1', -1, 0)])->assertStatus(422)->assertJsonPath('error.code', 'layout_out_of_bounds');
    ($this->save)([($this->box)('T1', 0, 0, 4, 4, 45)])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});

it('needs tables.manage', function () {
    ($this->save)([($this->box)('T1', 0, 0)], 'cashier')->assertStatus(403);
});
