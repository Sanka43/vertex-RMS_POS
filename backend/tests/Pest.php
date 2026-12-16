<?php

use Tests\TestCase;

pest()->extend(TestCase::class)
    ->beforeEach(fn () => $this->resetPlatform())
    ->afterEach(fn () => $this->dropTestTenants())
    ->in('Feature', 'Security');

/**
 * A UTC calendar day relative to the real clock (default tomorrow), as Y-m-d. Tests that freeze time use it
 * instead of a fixed date, so they stay inside the tenant's subscription period whatever day they run.
 */
function testDay(int $daysFromNow = 1): string
{
    return now('UTC')->addDays($daysFromNow)->toDateString();
}
