<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/../M10/QrSetup.php';

/** M10d §d3: item image upload/replace/delete and the POS / QR channel flag. */
beforeEach(function () {
    qrSetup($this);
    // The seeded manager is branch-scoped; menu.manage is a business-level right, so scope it to the main business.
    ($this->in)(fn () => DB::connection('tenant')->table('user_roles')
        ->where('user_id', DB::connection('tenant')->table('users')->where('email', "manager@{$this->tenant->slug}.test")->value('id'))->update(['branch_id' => null]));
    Cache::flush();
    Storage::fake('public');
    $this->img = fn (string $who = 'manager', ?UploadedFile $f = null, ?string $item = null) => ($this->req)($who, 'POST',
        '/menu-items/'.($item ?? $this->ids['teaItem']).'/image', ['image' => $f ?? UploadedFile::fake()->image('../../evil name.png', 2400, 1600)]);
    $this->channels = fn (array $c) => ($this->req)('manager', 'PATCH', "/menu-items/{$this->ids['teaItem']}", ['channels' => $c]);
});

it('re-encodes an upload to WebP under the tenant path, replaces and deletes it, and audits both', function () {
    $d = ($this->img)()->assertOk()->json('data');
    $path = ($this->in)(fn () => DB::connection('tenant')->table('menu_items')->where('id', $this->ids['teaItem'])->first(['image_path', 'thumb_path']));
    expect($path->image_path)->toMatch('#^tenants/'.$this->tenant->id.'/menu/[0-9a-f-]{36}\.webp$#')
        ->and($path->thumb_path)->toBe(str_replace('.webp', '_thumb.webp', $path->image_path))
        ->and($d['image_url'])->toEndWith($path->image_path)->and($d['thumb_url'])->toEndWith($path->thumb_path);
    $disk = Storage::disk('public');
    expect(getimagesizefromstring($disk->get($path->image_path)))->toMatchArray([0 => 1200, 1 => 800, 'mime' => 'image/webp'])
        ->and(getimagesizefromstring($disk->get($path->thumb_path))[0])->toBe(400);

    // Branch (POS) menu carries the urls.
    $pos = collect(($this->req)('cashier', 'GET', "{$this->b}/menu")->assertOk()->json('data.categories'))->flatMap(fn ($c) => $c['items'])->firstWhere('id', $this->ids['teaItem']);
    expect($pos['image_url'])->toBe($d['image_url'])->and($pos['thumb_url'])->toBe($d['thumb_url']);

    ($this->img)()->assertOk();
    expect($disk->exists($path->image_path))->toBeFalse()->and($disk->exists($path->thumb_path))->toBeFalse()
        ->and($disk->allFiles("tenants/{$this->tenant->id}/menu"))->toHaveCount(2);

    ($this->req)('manager', 'DELETE', "/menu-items/{$this->ids['teaItem']}/image")->assertOk()->assertJsonPath('data.image_url', null)->assertJsonPath('data.thumb_url', null);
    expect($disk->allFiles())->toBeEmpty();
    $actions = ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->whereIn('action', ['menu_item_image_updated', 'menu_item_image_removed'])->pluck('action')->all());
    expect($actions)->toEqualCanonicalizing(['menu_item_image_updated', 'menu_item_image_updated', 'menu_item_image_removed']);
});

it('refuses the wrong type, oversize files, fake images and sides over 4000 px with 422', function () {
    ($this->img)('manager', UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'))->assertUnprocessable()->assertJsonValidationErrors('image', 'error.details');
    ($this->img)('manager', UploadedFile::fake()->image('big.jpg')->size(2049))->assertUnprocessable()->assertJsonValidationErrors('image', 'error.details');
    ($this->img)('manager', UploadedFile::fake()->createWithContent('x.png', '<?php echo 1;'))->assertUnprocessable()->assertJsonValidationErrors('image', 'error.details');
    ($this->img)('manager', UploadedFile::fake()->image('wide.png', 4001, 10))->assertUnprocessable()->assertJsonValidationErrors('image', 'error.details');
    expect(Storage::disk('public')->allFiles())->toBeEmpty();
});

it('needs menu.manage on the item business', function () {
    ($this->img)('cashier')->assertForbidden();
    ($this->req)('cashier', 'DELETE', "/menu-items/{$this->ids['teaItem']}/image")->assertForbidden();

    $other = ($this->req)('owner', 'POST', '/businesses', ['name' => 'Second Co', 'business_code' => 'SEC'])->assertCreated()->json('data.id');
    $cat = ($this->req)('owner', 'POST', '/menu-categories', ['business_id' => $other, 'name' => 'Other'])->assertCreated()->json('data.id');
    $item = ($this->req)('owner', 'POST', '/menu-items', ['business_id' => $other, 'category_id' => $cat, 'name' => 'Y', 'base_price' => 5])->assertCreated()->json('data.id');
    expect(($this->img)('manager', null, $item)->status())->toBeIn([403, 404]);
    ($this->req)('manager', 'POST', '/menu-items/'.(string) Str::uuid().'/image', ['image' => UploadedFile::fake()->image('a.png')])->assertNotFound();
    expect(Storage::disk('public')->allFiles())->toBeEmpty();
});

it('validates channels as a non-empty subset of pos and qr', function () {
    ($this->channels)([])->assertUnprocessable();
    ($this->channels)(['web'])->assertUnprocessable();
    ($this->channels)(['qr', 'qr'])->assertUnprocessable();
    ($this->channels)(['qr'])->assertOk()->assertJsonPath('data.channels', ['qr']);
});

it('hides POS-only items from the QR menu and refuses them on a QR order', function () {
    ($this->channels)(['pos'])->assertOk();
    ($this->seat)('T1');
    $tok = ($this->tokenFor)('T1')['token'];
    [$menu, $c] = ($this->scan)($tok);
    $ids = collect($menu->assertOk()->json('data.menu.categories') ?? $menu->json('data.categories'))->flatMap(fn ($c) => $c['items'])->pluck('id');
    expect($ids)->not->toContain($this->ids['teaItem'])->and(str_contains($menu->getContent(), $this->ids['teaItem']))->toBeFalse();
    ($this->submit)($tok, $c, [($this->qrLine)()])->assertUnprocessable()->assertJsonPath('error.code', 'item_not_on_channel');
});

it('hides QR-only items from the POS menu and refuses them on a POS order', function () {
    ($this->seat)('T1'); // seated before the item turns QR-only
    ($this->channels)(['qr'])->assertOk();
    $pos = collect(($this->req)('cashier', 'GET', "{$this->b}/menu")->json('data.categories'))->flatMap(fn ($c) => $c['items'])->pluck('id');
    expect($pos)->not->toContain($this->ids['teaItem']);
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]])
        ->assertUnprocessable()->assertJsonPath('error.code', 'item_not_on_channel');

    // Still orderable from QR.
    $tok = ($this->tokenFor)('T1')['token'];
    [, $c] = ($this->scan)($tok);
    expect(($this->submit)($tok, $c, [($this->qrLine)()])->status())->toBeIn([200, 201]);
});

/** Review fix: a tiny PNG header claiming 30000×30000 must be refused before GD decodes it. */
function m10dPngHeader(int $w, int $h): string
{
    $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

    return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0))
        .$chunk('IDAT', gzcompress(str_repeat("\0", 64))).$chunk('IEND', '');
}

it('refuses a small PNG claiming huge dimensions and a GIF with 422 before decoding', function () {
    $huge = UploadedFile::fake()->createWithContent('huge.png', m10dPngHeader(30000, 30000));
    expect($huge->getSize())->toBeLessThan(2048 * 1024);
    ($this->img)('manager', $huge)->assertUnprocessable()->assertJsonValidationErrors('image', 'error.details');
    $gif = UploadedFile::fake()->createWithContent('a.png', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
    ($this->img)('manager', $gif)->assertUnprocessable()->assertJsonValidationErrors('image', 'error.details');
    expect(Storage::disk('public')->allFiles())->toBeEmpty();
});

it('refuses a POS-only component inside a QR combo with combo_selection_invalid', function () {
    $cat = ($this->in)(fn () => DB::connection('tenant')->table('menu_items')->where('id', $this->ids['teaItem'])->value('category_id'));
    $combo = ($this->req)('manager', 'POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $cat, 'name' => 'Tea Combo',
        'base_price' => '500.00', 'kind' => 'combo'])->assertCreated()->json('data');
    $group = ($this->req)('manager', 'PUT', "/menu-items/{$combo['id']}/combo-groups", ['groups' => [['name' => 'Drink', 'min_select' => 1, 'max_select' => 1,
        'choices' => [['item_variant_id' => $this->ids['tea'], 'is_default' => true]]]]])->assertOk()->json('data.combo_groups.0.id');
    ($this->channels)(['pos'])->assertOk();
    ($this->seat)('T1');
    $tok = ($this->tokenFor)('T1')['token'];
    [, $c] = ($this->scan)($tok);
    $line = ['menu_item_id' => $combo['id'], 'variant_id' => $combo['variants'][0]['id'], 'modifier_ids' => [], 'qty' => 1,
        'components' => [['group_id' => $group, 'item_variant_id' => $this->ids['tea']]]];
    ($this->submit)($tok, $c, [$line])->assertUnprocessable()->assertJsonPath('error.code', 'combo_selection_invalid')
        ->assertJsonPath("error.details.groups.{$group}", 'Ceylon Tea is not offered on this channel.');
});
