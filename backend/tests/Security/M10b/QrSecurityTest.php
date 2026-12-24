<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Feature/M10/QrSetup.php';

/** M10b security acceptance checks #1, #3, #8, #9, #11, #12, #13, #14 (docs/m10b-security.md §12). */
beforeEach(function () {
    qrSetup($this);
    Cache::flush();
});

it('#1 answers unknown, wrong-tenant and malformed tokens with one identical 404; rotated token gets 410', function () {
    [$other, $inOther] = qrSecondTenant($this);
    // A real token of the other tenant, presented to this tenant.
    $otherMgr = $this->json('POST', '/api/v1/auth/login', ['email' => "manager@{$other->slug}.test", 'password' => $this->pw], ['X-Tenant' => $other->slug])->json('data.token');
    $otherBranch = $inOther(fn () => DB::connection('tenant')->table('branches')->where('branch_code', 'MAIN')->value('id'));
    $otherTable = $inOther(fn () => DB::connection('tenant')->table('dining_tables')->where('branch_id', $otherBranch)->where('code', 'T1')->value('id'));
    app('auth')->forgetGuards();
    $foreign = $this->json('POST', "/api/v1/branches/{$otherBranch}/qr/tokens", ['table_id' => $otherTable], ['X-Tenant' => $other->slug, 'Authorization' => "Bearer {$otherMgr}"])
        ->assertSuccessful()->json('data.token');

    $bodies = [];
    foreach ([rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='), $foreign, 'x', str_repeat('%', 50), str_repeat('a', 500)] as $bad) {
        $r = ($this->pub)('GET', '/'.rawurlencode($bad));
        $r->assertStatus(404);
        $bodies[] = json_encode(collect($r->json())->except('meta')->all());
    }
    expect(array_unique($bodies))->toHaveCount(1);

    ($this->seat)('T1');
    $tok = ($this->tokenFor)('T1');
    ($this->req)('manager', 'POST', "{$this->b}/qr/tokens/{$tok['id']}/rotate")->assertSuccessful();
    ($this->pub)('GET', '/'.rawurlencode($tok['token']))->assertStatus(410);
});

it('#3 each limiter answers 429 with Retry-After and another table keeps working', function () {
    ($this->seat)('T1');
    ($this->seat)('T2');
    $t1 = ($this->tokenFor)('T1')['token'];
    $t2 = ($this->tokenFor)('T2')['token'];
    [, $c1] = ($this->scan)($t1);
    [, $c2] = ($this->scan)($t2);
    ($this->branchSet)(['qr_requires_approval' => true]);

    // qr-browse 30/min per token+IP.
    $last = null;
    for ($i = 0; $i < 31; $i++) {
        $last = ($this->pub)('GET', '/'.rawurlencode($t1), [], $c1, [], '10.0.0.9');
    }
    $last->assertStatus(429)->assertHeader('Retry-After');
    ($this->pub)('GET', '/'.rawurlencode($t2), [], $c2, [], '10.0.0.9')->assertOk();

    // qr-submit 6/10 min per session.
    for ($i = 0; $i < 6; $i++) {
        ($this->submit)($t1, $c1, [($this->qrLine)()])->assertSuccessful();
    }
    ($this->submit)($t1, $c1, [($this->qrLine)()])->assertStatus(429)->assertHeader('Retry-After');
    ($this->submit)($t2, $c2, [($this->qrLine)()])->assertSuccessful();

    // qr-request 3/5 min per session (dedupe returns the existing request, so alternate types are still counted).
    foreach (['waiter', 'bill', 'waiter'] as $type) {
        ($this->pub)('POST', '/session/requests', ['type' => $type], $c2)->assertSuccessful();
    }
    ($this->pub)('POST', '/session/requests', ['type' => 'bill'], $c2)->assertStatus(429)->assertHeader('Retry-After');

    // qr-404 20 invalid hits / 10 min per IP.
    for ($i = 0; $i < 20; $i++) {
        ($this->pub)('GET', '/nope'.$i, [], null, [], '10.0.0.77')->assertStatus(404);
    }
    ($this->pub)('GET', '/nope', [], null, [], '10.0.0.77')->assertStatus(429)->assertHeader('Retry-After');
    ($this->pub)('GET', '/'.rawurlencode($t2), [], $c2, [], '10.0.0.78')->assertOk();
});

it('#3 qr-submit-table caps all phones of one table at 15 per 10 min', function () {
    ($this->seat)('T1');
    ($this->seat)('T2');
    $t1 = ($this->tokenFor)('T1')['token'];
    $cookies = [];
    for ($p = 0; $p < 3; $p++) {
        [, $cookies[]] = ($this->scan)($t1, "10.0.1.$p");
    }
    $n = 0;
    foreach ($cookies as $c) {
        for ($i = 0; $i < 5; $i++, $n++) {
            ($this->submit)($t1, $c, [($this->qrLine)()])->assertSuccessful();
        }
    }
    [, $c4] = ($this->scan)($t1, '10.0.1.9');
    ($this->submit)($t1, $c4, [($this->qrLine)()])->assertStatus(429)->assertHeader('Retry-After');
    $t2 = ($this->tokenFor)('T2')['token'];
    [, $c] = ($this->scan)($t2);
    ($this->submit)($t2, $c, [($this->qrLine)()])->assertSuccessful();
});

it('#8 refuses POST without a matching Origin (403) and non-JSON bodies', function () {
    ($this->seat)('T1');
    $tok = ($this->tokenFor)('T1')['token'];
    [, $c] = ($this->scan)($tok);
    $uri = '/'.rawurlencode($tok).'/orders';
    $body = ['submit_id' => ($this->uuid)(), 'lines' => [($this->qrLine)()]];

    ($this->pub)('POST', $uri, $body, $c, ['Origin' => 'https://evil.example'])->assertStatus(403);
    // Missing Origin.
    app('auth')->forgetGuards();
    $this->withUnencryptedCookie('rms_qr', $c)->postJson("/api/public/qr{$uri}", $body, ['X-Tenant' => $this->tenant->slug])->assertStatus(403);
    ($this->pub)('POST', '/session/requests', ['type' => 'waiter'], $c, ['Origin' => 'null'])->assertStatus(403);
    // Form-encoded with the right origin.
    app('auth')->forgetGuards();
    $form = $this->withUnencryptedCookie('rms_qr', $c)->post("/api/public/qr{$uri}", $body, ['X-Tenant' => $this->tenant->slug, 'Origin' => $this->origin, 'Accept' => 'application/json']);
    expect($form->status())->toBeIn([403, 415, 422]);
    expect(($this->qrLines)())->toHaveCount(0);
});

it('#9 public responses expose only the allow-listed keys', function () {
    // A combo on the menu so the nested combo_groups / choices keys are part of the snapshot too.
    ($this->in)(fn () => DB::connection('tenant')->table('user_roles')
        ->where('user_id', DB::connection('tenant')->table('users')->where('email', "manager@{$this->tenant->slug}.test")->value('id'))->update(['branch_id' => null]));
    $cat = ($this->in)(fn () => DB::connection('tenant')->table('menu_items')->where('id', $this->ids['teaItem'])->value('category_id'));
    $combo = ($this->req)('manager', 'POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $cat, 'name' => 'Tea Combo',
        'base_price' => '500.00', 'kind' => 'combo'])->assertCreated()->json('data');
    ($this->req)('manager', 'PUT', "/menu-items/{$combo['id']}/combo-groups", ['groups' => [['name' => 'Drink', 'min_select' => 1, 'max_select' => 1,
        'choices' => [['item_variant_id' => $this->ids['tea'], 'is_default' => true]]]]])->assertOk();
    ($this->seat)('T1');
    $tok = ($this->tokenFor)('T1')['token'];
    [$menu, $c] = ($this->scan)($tok);
    $menu->assertOk();
    ($this->submit)($tok, $c, [($this->qrLine)()])->assertSuccessful();
    $status = ($this->pub)('GET', '/session/orders', [], $c)->assertOk();

    $keys = function ($v, string $path = '') use (&$keys): array {
        if (! is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $k => $x) {
            $p = is_int($k) ? "{$path}[]" : ($path === '' ? $k : "{$path}.{$k}");
            if (! is_int($k)) {
                $out[] = $p;
            }
            $out = array_merge($out, $keys($x, $p));
        }

        return array_values(array_unique($out));
    };
    $forbidden = '/(^|\.)(cost|cost_price|stock|recipe|sku|internal_code|user_id|user|created_by|tenant_id|branch_id|business_id|table_id|order_id|payment|payments|token_hash|cookie_hash|email)($|\.|\[)/';
    foreach ([$menu->json('data'), $status->json('data')] as $payload) {
        foreach ($keys($payload) as $k) {
            expect(preg_match($forbidden, $k))->toBe(0, "forbidden public key {$k}");
        }
    }
    // Snapshot of the exact key sets: any new key fails until the snapshot is updated on purpose.
    $snap = __DIR__.'/snapshots/public-keys.json';
    $now = ['menu' => $keys($menu->json('data')), 'status' => $keys($status->json('data'))];
    if (! is_file($snap)) {
        @mkdir(dirname($snap));
        file_put_contents($snap, json_encode($now, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->markTestIncomplete('Snapshot written; review tests/Security/M10b/snapshots/public-keys.json and rerun.');
    }
    $want = json_decode(file_get_contents($snap), true);
    expect($now['menu'])->toEqualCanonicalizing($want['menu'])->and($now['status'])->toEqualCanonicalizing($want['status']);
});

it('#11 the public QR bundle contains no auth, admin or POS code', function () {
    $dist = base_path('../frontend/dist/assets');
    expect(is_dir($dist))->toBeTrue('run `npm run build` in frontend first');
    $qr = glob("{$dist}/qr*.js") ?: [];
    expect($qr)->not->toBeEmpty('no separate qr entry chunk in frontend/dist/assets');
    $manifest = base_path('../frontend/dist/.vite/manifest.json');
    $files = $qr;
    if (is_file($manifest)) { // include every chunk the qr entry imports
        $m = json_decode(file_get_contents($manifest), true);
        $entry = collect($m)->first(fn ($c) => ($c['isEntry'] ?? false) && str_contains($c['src'] ?? '', 'qr'));
        $walk = function ($key) use (&$walk, $m, &$files, $dist) {
            $files[] = dirname($dist).'/'.$m[$key]['file'];
            foreach ($m[$key]['imports'] ?? [] as $i) {
                $walk($i);
            }
        };
        if ($entry) {
            $walk(array_search($entry, $m, true));
        }
    }
    foreach (array_unique($files) as $f) {
        $src = file_get_contents($f);
        foreach (['/api/v1/auth', 'Authorization', 'Bearer ', 'laravel-echo', 'pusher', 'localStorage', '/admin', 'cash-drawer', '/refunds'] as $needle) {
            expect(str_contains($src, $needle))->toBeFalse("{$needle} found in ".basename($f));
        }
    }
    // React's runtime contains the prop name itself, so raw-HTML injection is checked in our own QR source only.
    $srcDirs = [base_path('../frontend/src/qr'), base_path('../frontend/src/features/qr-public')];
    $checked = 0;
    foreach ($srcDirs as $dir) {
        expect(is_dir($dir))->toBeTrue("missing {$dir}");
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (! preg_match('/\.(tsx?|jsx?)$/', $file->getFilename())) {
                continue;
            }
            $checked++;
            $code = file_get_contents($file->getPathname());
            foreach (['dangerouslySetInnerHTML', 'innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write'] as $needle) {
                expect(str_contains($code, $needle))->toBeFalse("{$needle} found in ".$file->getFilename());
            }
        }
    }
    expect($checked)->toBeGreaterThan(0);
});

it('#12 a scan on a table that is not seated gets 423 and no session row, with approval on and off (H1)', function () {
    $tok = ($this->tokenFor)('T1')['token'];
    foreach ([true, false] as $approval) {
        ($this->branchSet)(['qr_requires_approval' => $approval]);
        [$r, $c] = ($this->scan)($tok);
        $r->assertStatus(423)->assertJsonPath('error.code', 'qr_table_not_seated');
        expect($c)->toBeNull()->and(($this->sessionCount)())->toBe(0);
    }
    ($this->seat)('T1');
    [$r, $c] = ($this->scan)($tok);
    $r->assertOk();
    expect($c)->not->toBeNull()->and(($this->sessionCount)())->toBe(1);
});

it('#13 sixth session create in 10 min from one token+IP gets 429 (M1)', function () {
    ($this->seat)('T1');
    $tok = ($this->tokenFor)('T1')['token'];
    for ($i = 0; $i < 5; $i++) {
        ($this->scan)($tok, '10.0.2.1')[0]->assertOk();
    }
    ($this->scan)($tok, '10.0.2.1')[0]->assertStatus(429)->assertHeader('Retry-After');
    expect(($this->sessionCount)())->toBe(5);
    ($this->scan)($tok, '10.0.2.2')[0]->assertOk();
});

it('#13 the 21st open session on one table gets 429 (M1)', function () {
    ($this->seat)('T1');
    $tok = ($this->tokenFor)('T1')['token'];
    for ($i = 0; $i < 20; $i++) {
        ($this->scan)($tok, "10.0.3.{$i}")[0]->assertOk();
    }
    ($this->scan)($tok, '10.0.3.99')[0]->assertStatus(429);
    expect(($this->sessionCount)())->toBe(20);
});

it('#14 a duplicate submit_id is stopped by the unique index even with the cache flushed (M2)', function () {
    ($this->seat)('T1');
    ($this->branchSet)(['qr_requires_approval' => false]);
    $tok = ($this->tokenFor)('T1')['token'];
    [, $c] = ($this->scan)($tok);
    $id = ($this->uuid)();

    $first = ($this->submit)($tok, $c, [($this->qrLine)(2)], $id)->assertSuccessful();
    Cache::flush(); // a cache-only guard forgets here
    $second = ($this->submit)($tok, $c, [($this->qrLine)(2)], $id)->assertSuccessful();
    expect($second->json('data'))->toEqual($first->json('data'))->and(($this->qrLines)())->toHaveCount(1);

    // The guarantee is the DB: a unique index covering exactly (qr_session_id, submit_id) must exist.
    $idx = ($this->in)(fn () => DB::connection('tenant')->select(<<<'SQL'
        SELECT i.relname AS name FROM pg_index x
        JOIN pg_class i ON i.oid = x.indexrelid
        WHERE x.indisunique AND (
            SELECT array_agg(a.attname::text ORDER BY a.attname) FROM pg_attribute a
            WHERE a.attrelid = x.indrelid AND a.attnum = ANY(x.indkey)
        ) = ARRAY['qr_session_id', 'submit_id']
    SQL));
    expect($idx)->not->toBeEmpty('no unique index on (qr_session_id, submit_id)');
});
