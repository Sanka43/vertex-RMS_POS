<?php

// docs/m9-spec.md §3 "Also check": the local disk's `serve` option is off, since nothing is handed out from storage.

use Illuminate\Support\Facades\Route;

it('does not serve the local disk over HTTP', function () {
    expect(config('filesystems.disks.local.serve'))->toBeFalse();

    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri());
    expect($uris->filter(fn ($u) => str_starts_with($u, 'storage/')))->toBeEmpty();

    $this->get('/storage/anything.txt')->assertNotFound();
});
