<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The CI matrix job named for a database runs its tests on that database, not silently on another. */
class TestDatabaseTest extends TestCase
{
    public function test_tests_run_on_the_database_the_ci_job_names(): void
    {
        $expected = getenv('GITHUB_ACTIONS') === 'true' && getenv('CI_TEST_DB') ? getenv('CI_TEST_DB') : 'sqlite';

        $this->assertSame($expected, DB::connection()->getDriverName());
    }
}
