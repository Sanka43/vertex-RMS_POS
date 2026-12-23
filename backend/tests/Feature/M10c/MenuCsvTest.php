<?php

use App\Modules\Menu\ItemVariant;
use App\Modules\Menu\MenuItem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M3/Setup.php';

/** M10c c6 (docs/m10c-spec.md §c6): menu CSV export, import preview and all-or-nothing apply. */
beforeEach(function () {
    m3Setup($this, false);
    $this->owner = ($this->as)('owner');
    $this->export = fn () => ($this->owner)('GET', "/menu-items/export?business_id={$this->biz}");
    $this->import = fn (string $csv, string $mode = 'preview', string $who = 'owner') => ($this->as)($who)('POST', '/menu-items/import', [
        'business_id' => $this->biz, 'mode' => $mode, 'file' => UploadedFile::fake()->createWithContent('menu.csv', $csv),
    ]);
    $this->head = "item_id,category,name,description,variant,base_price,sort_order,is_active\r\n";
    $this->counts = fn () => ($this->in)(fn () => [MenuItem::query()->count(), ItemVariant::query()->count()]);
});

it('exports UTF-8 CSV with BOM and CRLF, and the export imports back unchanged', function () {
    $res = ($this->export)()->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    $csv = $res->getContent();
    expect(str_starts_with($csv, "\u{FEFF}item_id,category,name"))->toBeTrue()->and($csv)->toContain("\r\n");
    expect($csv)->toContain('Chicken Kottu')->toContain(',Large,1650.00,');

    $before = ($this->counts)();
    $p = ($this->import)($csv, 'apply')->assertOk()->assertJsonPath('data.applied', true);
    expect($p->json('data.counts.unchanged'))->toBe($p->json('data.counts') ? array_sum($p->json('data.counts')) : 0)
        ->and($p->json('data.result'))->toBe(['items_created' => 0, 'items_updated' => 0]);
    expect(($this->counts)())->toBe($before);
});

it('escapes formula cells on export and strips the escape on import', function () {
    $cat = ($this->in)(fn () => DB::connection('tenant')->table('menu_categories')->where('name', 'Kottu')->value('id'));
    // Written directly: the HTTP layer trims tab/CR, but data from other paths may still hold them.
    ($this->in)(function () use ($cat) {
        foreach (['=1+1' => 'A', '+cmd' => 'B', '-2' => 'C', '@SUM(A1)' => 'D', "\tTab" => 'E', "\rCr" => 'F'] as $desc => $n) {
            $item = MenuItem::create(['business_id' => $this->biz, 'category_id' => $cat, 'name' => "Esc {$n}", 'description' => $desc]);
            ItemVariant::create(['menu_item_id' => $item->id, 'name' => 'Regular', 'base_price' => '100.00']);
        }
    });
    $csv = ($this->export)()->getContent();
    expect($csv)->toContain(",'=1+1,")->toContain(",'+cmd,")->toContain(",'-2,")->toContain(",'@SUM(A1),")
        ->toContain(",'\tTab,")->toContain(",\"'\rCr\",");
    expect(preg_match('/,[=+\-@]/', str_replace([',-', ''], '', $csv)))->toBe(0);

    $p = ($this->import)($csv)->assertOk();
    expect($p->json('data.counts.error'))->toBe(0)->and($p->json('data.counts.update'))->toBe(2); // only the tab/CR rows change (import trims cells); =,+,-,@ round-trip unchanged
});

it('previews creates and updates without writing anything, then applies them with one audit row', function () {
    $item = ($this->in)(fn () => MenuItem::query()->where('name', 'Chicken Kottu')->firstOrFail());
    $csv = $this->head
        ."{$item->id},Kottu,Chicken Kottu,,Large,1700.00,10,yes\r\n"
        .",Kottu,Veg Kottu,Fresh,,900,5,\r\n"
        .",Kottu,Mutton Kottu,,Regular,1800,,yes\r\n"
        .",Kottu,Mutton Kottu,,Large,2200.5,,no\r\n";
    $before = ($this->counts)();
    $audits = ($this->auditCount)();

    $p = ($this->import)($csv)->assertOk()->assertJsonPath('data.applied', false)->assertJsonPath('data.mode', 'preview');
    expect($p->json('data.counts'))->toBe(['create' => 3, 'update' => 1, 'unchanged' => 0, 'error' => 0, 'skipped' => 0]);
    expect($p->json('data.rows.0'))->toMatchArray(['line' => 2, 'item_id' => $item->id, 'status' => 'update', 'messages' => []]);
    expect(($this->counts)())->toBe($before)->and(($this->auditCount)())->toBe($audits);

    ($this->import)($csv, 'apply')->assertOk()->assertJsonPath('data.result', ['items_created' => 2, 'items_updated' => 1]);
    expect(($this->counts)())->toBe([$before[0] + 2, $before[1] + 3]);
    ($this->in)(function () use ($item) {
        expect($item->variants()->where('name', 'Large')->value('base_price'))->toBe('1700.00');
        expect(MenuItem::query()->where('name', 'Veg Kottu')->first()->variants->pluck('name')->all())->toBe(['Regular']);
        expect(ItemVariant::query()->where('name', 'Large')->whereHas('item', fn ($q) => $q->where('name', 'Mutton Kottu'))->first())
            ->base_price->toBe('2200.50')->is_active->toBeFalse();
        $log = DB::connection('tenant')->table('audit_logs')->where('action', 'menu.import')->get();
        expect($log)->toHaveCount(1);
        expect(json_decode($log[0]->new_values, true))->toMatchArray(['items_created' => 2, 'items_updated' => 1]);
    });
});

it('applies nothing when one row is bad', function () {
    $csv = $this->head.",Kottu,Good Kottu,,,900,,\r\n,Kottu,Bad Kottu,,,-5,,\r\n";
    $before = ($this->counts)();
    $res = ($this->import)($csv, 'apply')->assertUnprocessable()->assertJsonPath('error.code', 'csv_has_errors');
    expect($res->json('error.details.rows'))->toHaveCount(1)->and($res->json('error.details.rows.0.line'))->toBe(3);
    expect(($this->counts)())->toBe($before);
    expect(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'menu.import')->count()))->toBe(0);
});

it('rejects an item_id of another business, unknown ids, unknown categories and duplicate names as row errors', function () {
    $other = ($this->in)(function () {
        $biz = DB::connection('tenant')->table('businesses')->first();
        $id = (string) Str::uuid7();
        DB::connection('tenant')->table('businesses')->insert(['id' => $id, 'name' => 'Other Biz', 'business_code' => 'OTHER'] + array_intersect_key((array) $biz, array_flip(['country_code', 'currency_code', 'timezone'])));
        $cat = (string) Str::uuid7();
        DB::connection('tenant')->table('menu_categories')->insert(['id' => $cat, 'business_id' => $id, 'name' => 'Kottu']);

        return MenuItem::create(['business_id' => $id, 'category_id' => $cat, 'name' => 'Foreign'])->id;
    });
    $csv = $this->head
        ."{$other},Kottu,Foreign,,Regular,100,,\r\n"
        .Str::uuid7().",Kottu,Ghost,,Regular,100,,\r\n"
        .",Desserts,Cake,,,500,,\r\n"
        .",Kottu,cheese kottu,,,500,,\r\n";
    $rows = ($this->import)($csv)->assertOk()->json('data.rows');
    expect(collect($rows)->pluck('status')->all())->toBe(['error', 'error', 'error', 'error']);
    expect($rows[0]['messages'])->toBe(['item_id is not an item of this business.'])
        ->and($rows[2]['messages'][0])->toContain('Unknown category')
        ->and($rows[3]['messages'][0])->toContain('already has this name');
});

it('refuses files over 1 MB or 2,000 rows, and a wrong header', function () {
    ($this->import)($this->head.str_repeat(',Kottu,X,'.str_repeat('a', 200).",,1,,\r\n", 6000))->assertUnprocessable()
        ->assertJsonValidationErrors(['file'], 'error.details'); // Aegis L2: refused by validation (max:1024)
    $rows = '';
    for ($i = 0; $i < 2001; $i++) {
        $rows .= ",Kottu,Item {$i},,,1,,\r\n";
    }
    ($this->import)($this->head.$rows)->assertUnprocessable()->assertJsonPath('error.code', 'csv_too_large');
    ($this->import)("name,price\r\nTea,1\r\n")->assertUnprocessable()->assertJsonPath('error.code', 'csv_bad_header');
});

it('lets a cashier export-view but not import', function () {
    ($this->import)($this->head, 'preview', 'cashier')->assertForbidden();
    ($this->as)('cashier')('GET', "/menu-items/export?business_id={$this->biz}")->assertOk();
});

it('counts an item whose only change is a variant price as updated, in the result and the audit row', function () {
    $csv = str_replace(',Large,1650.00,', ',Large,1660.00,', ($this->export)()->getContent());
    ($this->import)($csv, 'apply')->assertOk()->assertJsonPath('data.result', ['items_created' => 0, 'items_updated' => 1]);
    ($this->in)(function () {
        $log = DB::connection('tenant')->table('audit_logs')->where('action', 'menu.import')->sole();
        expect(json_decode($log->new_values, true))->toMatchArray(['items_created' => 0, 'items_updated' => 1, 'rows_updated' => 1]);
    });
});

it('gives import its own rate limit, not shared with ordinary menu requests', function () {
    for ($i = 0; $i < 25; $i++) {
        ($this->owner)('GET', "/menu-items?business_id={$this->biz}")->assertOk();
        app('auth')->forgetGuards();
    }
    ($this->import)($this->head)->assertOk();
    app('auth')->forgetGuards();
    ($this->import)($this->head)->assertOk();
});

it('rejects a row that references an archived item', function () {
    $csv = ($this->export)()->getContent();
    $id = ($this->in)(fn () => DB::connection('tenant')->table('menu_items')->where('name', 'Chicken Kottu')->value('id'));
    ($this->in)(fn () => DB::connection('tenant')->table('menu_items')->where('id', $id)->update(['archived_at' => now()]));
    $rows = collect(($this->import)($csv)->assertOk()->json('data.rows'))->where('item_id', null)->filter(fn ($r) => $r['messages'] === ['Item is archived.']);
    expect($rows)->not->toBeEmpty();
    ($this->import)($csv, 'apply')->assertUnprocessable()->assertJsonPath('error.code', 'csv_has_errors');
});

it('keys the import limiter on the resolved tenant and user', function () {
    for ($i = 0; $i < 20; $i++) {
        ($this->import)($this->head)->assertOk();
        app('auth')->forgetGuards();
    }
    ($this->import)($this->head)->assertStatus(429);
});
