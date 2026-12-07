<?php

use Tests\TestCase;

pest()->extend(TestCase::class)
    ->beforeEach(fn () => $this->resetPlatform())
    ->afterEach(fn () => $this->dropTestTenants())
    ->in('Feature', 'Security');
