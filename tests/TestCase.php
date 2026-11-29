<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestDatabaseGuard;

abstract class TestCase extends BaseTestCase
{
    /**
     * Start every test from an empty MongoDB test database.
     *
     * The guard runs before anything is written or dropped: only the dedicated
     * blog_testing database, in the testing environment, can be reset.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $database = DB::connection('mongodb')->getDatabase();

        TestDatabaseGuard::reset(
            $database->getDatabaseName(),
            $this->app->environment(),
            fn () => $database->drop(),
        );
    }
}
