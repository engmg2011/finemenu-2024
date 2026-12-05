<?php

namespace Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();
        // Eloquent caches each model's table columns (for mass assignment) in a static. Tests
        // build different schemas (hand-made or real migrations), so start from a clean cache,
        // otherwise attributes missing from an earlier test's schema are silently dropped.
        (fn() => static::$guardableColumns = [])->bindTo(null, Model::class)();
    }
}
