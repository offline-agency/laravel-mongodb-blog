<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestDatabaseGuard;

class TestDatabaseGuardTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedTargets(): iterable
    {
        yield 'a name that merely contains "test"' => ['contest_live', 'testing'];
        yield 'the demo application database' => ['blog', 'testing'];
        yield 'the Laravel default database' => ['laravel', 'testing'];
        yield 'a name with the test name as prefix' => ['blog_testing_copy', 'testing'];
        yield 'a different case' => ['BLOG_TESTING', 'testing'];
        yield 'the test database outside the testing environment' => ['blog_testing', 'local'];
        yield 'the test database in production' => ['blog_testing', 'production'];
    }

    #[DataProvider('refusedTargets')]
    public function test_it_never_drops_a_database_that_is_not_the_test_database(string $database, string $environment): void
    {
        $drops = 0;

        try {
            TestDatabaseGuard::reset($database, $environment, function () use (&$drops): void {
                $drops++;
            });
            $this->fail('The guard accepted '.$database.' in '.$environment);
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($database, $exception->getMessage());
        }

        $this->assertSame(0, $drops, 'drop() must not be called');
    }

    public function test_it_drops_the_dedicated_test_database_in_the_testing_environment(): void
    {
        $drops = 0;

        TestDatabaseGuard::reset('blog_testing', 'testing', function () use (&$drops): void {
            $drops++;
        });

        $this->assertSame(1, $drops);
    }
}
