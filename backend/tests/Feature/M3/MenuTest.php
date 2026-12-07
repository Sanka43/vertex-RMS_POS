<?php

require_once __DIR__.'/Setup.php';

use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use Illuminate\Support\Facades\Artisan;

beforeEach(fn () => m3Setup($this));

it('lists, creates, updates, archives and restores categories with an audit row per write', function () {
    $owner = ($this->as)('owner');
    $list = $owner('GET', '/menu-categories')->assertOk();
    expect($list->json('meta'))->toMatchArray(['total' => 3, 'page' => 1, 'per_page' => 50]);
    expect($list->json('data.0.item_count'))->toBe(2);

    $before = ($this->auditCount)();
    $id = $owner('POST', '/menu-categories', ['business_id' => $this->biz, 'name' => 'Desserts', 'sort_order' => 40])
        ->assertCreated()->assertJsonPath('message', 'Category created')->json('data.id');
    $owner('PATCH', "/menu-categories/{$id}", ['description' => 'Sweet things'])->assertOk()->assertJsonPath('data.description', 'Sweet things');
    $owner('POST', "/menu-categories/{$id}/archive")->assertOk();
    expect(collect($owner('GET', '/menu-categories')->json('data'))->pluck('id'))->not->toContain($id);
    expect(collect($owner('GET', '/menu-categories?include_archived=1')->json('data'))->pluck('id'))->toContain($id);
    $owner('POST', "/menu-categories/{$id}/restore")->assertOk()->assertJsonPath('data.archived_at', null);
    expect(($this->auditCount)() - $before)->toBe(4);

    // 422: duplicate name (case-insensitive), category that still has items.
    $owner('POST', '/menu-categories', ['business_id' => $this->biz, 'name' => 'kottu'])->assertUnprocessable()
        ->assertJsonValidationErrors('name', 'error.details');
    $kottu = collect($list->json('data'))->firstWhere('name', 'Kottu')['id'];
    $owner('POST', "/menu-categories/{$kottu}/archive")->assertUnprocessable()->assertJsonPath('error.code', 'category_has_items');
});

it('creates an item with a default Regular variant and money as strings', function () {
    $owner = ($this->as)('owner');
    $category = $owner('GET', '/menu-categories')->json('data.0.id');
    $group = $owner('GET', '/modifier-groups')->json('data.0.id');

    $item = $owner('POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $category, 'name' => 'Egg Kottu',
        'sku' => 'KOT-EGG', 'base_price' => 1250, 'modifier_group_ids' => [$group]])->assertCreated();
    expect($item->json('data.variants'))->toHaveCount(1);
    expect($item->json('data.variants.0'))->toMatchArray(['name' => 'Regular', 'base_price' => '1250.00', 'is_active' => true]);
    expect($item->json('data.modifier_groups.0.id'))->toBe($group);
    $id = $item->json('data.id');

    // D18: business_id on the pivot is filled by the server.
    expect(($this->in)(fn () => DB::connection('tenant')->table('menu_item_modifier_groups')->where('menu_item_id', $id)->value('business_id')))->toBe($this->biz);

    $owner('GET', "/menu-items/{$id}")->assertOk()->assertJsonPath('data.category_name', 'Kottu');
    $owner('GET', '/menu-items?search=egg')->assertOk()->assertJsonPath('meta.total', 1);
    $owner('PATCH', "/menu-items/{$id}", ['name' => 'Egg Kottu Special'])->assertOk()->assertJsonPath('message', 'Item updated');
    $owner('PUT', "/menu-items/{$id}/modifier-groups", ['modifier_group_ids' => []])->assertOk()->assertJsonPath('data.modifier_groups', []);
    $owner('POST', "/menu-items/{$id}/archive")->assertOk();
    $owner('POST', "/menu-items/{$id}/restore")->assertOk();

    // Variants: add, then refuse to deactivate the last active one.
    $large = $owner('POST', "/menu-items/{$id}/variants", ['name' => 'Large', 'base_price' => '1650.5'])
        ->assertCreated()->assertJsonPath('data.base_price', '1650.50')->json('data.id');
    $regular = $item->json('data.variants.0.id');
    $owner('PATCH', "/menu-items/{$id}/variants/{$regular}", ['is_active' => false])->assertOk();
    $owner('PATCH', "/menu-items/{$id}/variants/{$large}", ['is_active' => false])->assertUnprocessable()
        ->assertJsonPath('error.code', 'last_active_variant');

    // 422s: no price, bad money, duplicate sku.
    $owner('POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $category, 'name' => 'X'])
        ->assertUnprocessable()->assertJsonValidationErrors('base_price', 'error.details');
    $owner('POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $category, 'name' => 'X', 'base_price' => '1.234'])
        ->assertUnprocessable()->assertJsonValidationErrors('base_price', 'error.details');
    $owner('POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $category, 'name' => 'X', 'sku' => 'KOT-CHK', 'base_price' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('sku', 'error.details');
});

it('rejects cross-business ids with 422 and items under an archived category', function () {
    $owner = ($this->as)('owner');
    $other = $owner('POST', '/businesses', ['name' => 'Second Co', 'business_code' => 'SEC'])->assertCreated()->json('data.id');
    $otherCat = $owner('POST', '/menu-categories', ['business_id' => $other, 'name' => 'Other'])->assertCreated()->json('data.id');
    $otherGroup = $owner('POST', '/modifier-groups', ['business_id' => $other, 'name' => 'Other'])->assertCreated()->json('data.id');
    $item = $owner('GET', "/menu-items?business_id={$other}")->assertOk()->assertJsonPath('meta.total', 0);
    $myCat = $owner('GET', "/menu-categories?business_id={$this->biz}")->json('data.0.id');

    $owner('POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $otherCat, 'name' => 'X', 'base_price' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('category_id', 'error.details');
    $owner('POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $myCat, 'name' => 'X', 'base_price' => 1, 'modifier_group_ids' => [$otherGroup]])
        ->assertUnprocessable()->assertJsonValidationErrors('modifier_group_ids.0', 'error.details');

    // Variant from another business in branch prices.
    $otherItem = $owner('POST', '/menu-items', ['business_id' => $other, 'category_id' => $otherCat, 'name' => 'Y', 'base_price' => 5])->assertCreated();
    $owner('PUT', "/branches/{$this->main->id}/menu-prices", ['prices' => [['item_variant_id' => $otherItem->json('data.variants.0.id'), 'price' => 1, 'is_available' => true]]])
        ->assertUnprocessable()->assertJsonValidationErrors('prices.0.item_variant_id', 'error.details');

    // Archived parent.
    $empty = $owner('POST', '/menu-categories', ['business_id' => $this->biz, 'name' => 'Empty'])->json('data.id');
    $owner('POST', "/menu-categories/{$empty}/archive")->assertOk();
    $owner('POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $empty, 'name' => 'X', 'base_price' => 1])
        ->assertUnprocessable()->assertJsonPath('error.code', 'parent_archived');

    // With two businesses, lists need a business_id.
    $owner('GET', '/menu-categories')->assertUnprocessable()->assertJsonValidationErrors('business_id', 'error.details');
});

it('manages modifier groups and options with select rules', function () {
    $owner = ($this->as)('owner');
    $group = $owner('POST', '/modifier-groups', ['business_id' => $this->biz, 'name' => 'Sauces', 'min_select' => 0, 'max_select' => 2,
        'options' => [['name' => 'Chilli', 'price_delta' => 0], ['name' => 'Garlic', 'price_delta' => '50']]])->assertCreated();
    expect($group->json('data.options.1.price_delta'))->toBe('50.00');
    $id = $group->json('data.id');

    $owner('GET', "/modifier-groups/{$id}")->assertOk()->assertJsonPath('data.item_count', 0);
    $owner('GET', '/modifier-groups')->assertOk()->assertJsonPath('meta.total', 3);
    $owner('PATCH', "/modifier-groups/{$id}", ['name' => 'Sauce'])->assertOk();
    $opt = $owner('POST', "/modifier-groups/{$id}/options", ['name' => 'Mint'])->assertCreated()->json('data.id');
    $owner('PATCH', "/modifier-groups/{$id}/options/{$opt}", ['price_delta' => 20])->assertOk()->assertJsonPath('data.price_delta', '20.00');
    $owner('POST', "/modifier-groups/{$id}/archive")->assertOk();
    $owner('POST', "/modifier-groups/{$id}/options", ['name' => 'Soy'])->assertUnprocessable()->assertJsonPath('error.code', 'parent_archived');
    $owner('POST', "/modifier-groups/{$id}/restore")->assertOk();

    // 422: max < min, max above active options, deactivating below max.
    $owner('POST', '/modifier-groups', ['business_id' => $this->biz, 'name' => 'Bad', 'min_select' => 3, 'max_select' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('max_select', 'error.details');
    $owner('POST', '/modifier-groups', ['business_id' => $this->biz, 'name' => 'Bad', 'max_select' => 3, 'options' => [['name' => 'One']]])
        ->assertUnprocessable()->assertJsonPath('error.code', 'max_select_exceeds_options');
    $owner('PATCH', "/modifier-groups/{$id}", ['max_select' => 3])->assertOk();
    $owner('PATCH', "/modifier-groups/{$id}/options/{$opt}", ['is_active' => false])->assertUnprocessable()
        ->assertJsonPath('error.code', 'max_select_exceeds_options');
});

it('applies branch prices, availability and tax links to the branch menu', function () {
    $manager = ($this->as)('manager'); // MAIN branch manager
    $menu = fn () => collect($manager('GET', "/branches/{$this->main->id}/menu")->assertOk()->json('data.categories'))
        ->flatMap(fn ($c) => $c['items'])->keyBy('name');
    $kottu = $menu()['Chicken Kottu'];
    [$regular, $large] = $kottu['variants'];

    // Seeded override wins; Large has none.
    expect($regular)->toMatchArray(['base_price' => '1250.00', 'price' => '1300.00', 'is_overridden' => true]);
    expect($large)->toMatchArray(['price' => '1650.00', 'is_overridden' => false, 'is_available' => true]);

    $before = ($this->auditCount)();
    $manager('PUT', "/branches/{$this->main->id}/menu-prices", ['prices' => [
        ['item_variant_id' => $regular['id'], 'price' => null, 'is_available' => true],   // drop override
        ['item_variant_id' => $large['id'], 'price' => null, 'is_available' => false],    // base price, unavailable
    ]])->assertOk()->assertJsonPath('message', 'Prices updated');
    expect(($this->auditCount)() - $before)->toBe(2);

    [$regular, $large] = $menu()['Chicken Kottu']['variants'];
    expect($regular)->toMatchArray(['price' => '1250.00', 'is_overridden' => false]);
    expect($large['is_available'])->toBeFalse();
    $available = collect($manager('GET', "/branches/{$this->main->id}/menu?available_only=1")->json('data.categories'))
        ->flatMap(fn ($c) => $c['items'])->firstWhere('name', 'Chicken Kottu');
    expect($available['variants'])->toHaveCount(1);

    // Tax links: replace with service charge only; another branch's profile is 422.
    [$vat, $service] = ($this->in)(fn () => [
        $this->main->taxProfiles()->where('tax_name', 'VAT')->value('id'),
        $this->main->taxProfiles()->where('tax_name', 'Service charge')->value('id'),
    ]);
    $kandyVat = ($this->in)(fn () => $this->kandy->taxProfiles()->where('tax_name', 'VAT')->value('id'));
    $manager('PUT', "/branches/{$this->main->id}/menu-items/{$kottu['id']}/tax-profiles", ['tax_profile_ids' => [$service]])
        ->assertOk()->assertJsonPath('data.tax_profile_ids', [$service]);
    expect($menu()['Chicken Kottu']['tax_profile_ids'])->toBe([$service]);
    $manager('PUT', "/branches/{$this->main->id}/menu-items/{$kottu['id']}/tax-profiles", ['tax_profile_ids' => [$kandyVat]])
        ->assertUnprocessable()->assertJsonValidationErrors('tax_profile_ids.0', 'error.details');
    $manager('PUT', "/branches/{$this->main->id}/menu-prices", ['prices' => [['item_variant_id' => $regular['id'], 'price' => -1, 'is_available' => true]]])
        ->assertUnprocessable();
});

it('enforces menu scopes: branch managers edit only their branch, never the shared menu', function () {
    $kandy = ($this->as)('kandy.manager');
    $cashier = ($this->as)('cashier');
    $owner = ($this->as)('owner');
    $category = $owner('GET', '/menu-categories')->json('data.0.id');
    $item = $owner('GET', '/menu-items')->json('data.0');
    $group = $owner('GET', '/modifier-groups')->json('data.0.id');
    $variant = $item['variants'][0]['id'];

    // Branch-scoped manager can read the business menu (Quill's assumption, via grants' business ids).
    $kandy('GET', '/menu-categories')->assertOk()->assertJsonPath('meta.total', 3);
    $kandy('GET', "/menu-items/{$item['id']}")->assertOk();
    $kandy('PUT', "/branches/{$this->kandy->id}/menu-prices", ['prices' => [['item_variant_id' => $variant, 'price' => 1400, 'is_available' => true]]])->assertOk();

    // ...but not the shared menu, and not another branch.
    $kandy('POST', '/menu-categories', ['business_id' => $this->biz, 'name' => 'Nope'])->assertForbidden();
    $kandy('POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $category, 'name' => 'X', 'base_price' => 1])->assertForbidden();
    $kandy('PATCH', "/menu-items/{$item['id']}", ['name' => 'X'])->assertForbidden();
    $kandy('PATCH', "/modifier-groups/{$group}", ['name' => 'X'])->assertForbidden();
    $kandy('PUT', "/branches/{$this->main->id}/menu-prices", ['prices' => [['item_variant_id' => $variant, 'price' => 1, 'is_available' => true]]])->assertForbidden();
    $kandy('GET', "/branches/{$this->main->id}/menu")->assertForbidden();

    // Cashier reads the branch menu, writes nothing.
    $cashier('GET', "/branches/{$this->main->id}/menu")->assertOk();
    $cashier('PUT', "/branches/{$this->main->id}/menu-prices", ['prices' => [['item_variant_id' => $variant, 'price' => 1, 'is_available' => true]]])->assertForbidden();
    $cashier('POST', '/menu-categories', ['business_id' => $this->biz, 'name' => 'Nope'])->assertForbidden();
    $cashier('POST', "/menu-items/{$item['id']}/archive")->assertForbidden();
});

it('does not let one tenant read another tenant\'s menu', function () {
    $other = $this->newTenant('Other Cafe');
    expect(Artisan::call('rms:demo', ['--slug' => $other->slug]))->toBe(0);
    $otherMain = app(TenantManager::class)->run($other, fn () => Branch::query()->where('branch_code', 'MAIN')->value('id'));

    // Our token against our tenant, asking for the other tenant's branch: unknown id here.
    ($this->as)('owner')('GET', "/branches/{$otherMain}/menu")->assertNotFound();
    // Our token sent to the other tenant is not valid there.
    app('auth')->forgetGuards();
    $this->getJson("/api/v1/branches/{$otherMain}/menu", ['X-Tenant' => $other->slug, 'Authorization' => 'Bearer '.$this->tokens['owner']])
        ->assertUnauthorized();
});
