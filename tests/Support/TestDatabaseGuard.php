<?php

namespace Tests\Support;

use RuntimeException;

/**
 * The only gate in front of the destructive reset that runs before every feature test.
 *
 * An exported MONGO_DATABASE wins over phpunit.xml unless the value is forced, so the
 * resolved database name is checked for exact equality, together with the environment.
 */
final class TestDatabaseGuard
{
    public const DATABASE = 'blog_testing';

    public const ENVIRONMENT = 'testing';

    public static function assertResettable(string $database, string $environment): void
    {
        if ($environment !== self::ENVIRONMENT) {
            throw new RuntimeException(sprintf(
                'Refusing to drop MongoDB database "%s": the application environment is "%s", expected "%s".',
                $database,
                $environment,
                self::ENVIRONMENT,
            ));
        }

        if ($database !== self::DATABASE) {
            throw new RuntimeException(sprintf(
                'Refusing to drop MongoDB database "%s": the test suite only resets "%s".',
                $database,
                self::DATABASE,
            ));
        }
    }

    /**
     * @param  callable(): void  $drop
     */
    public static function reset(string $database, string $environment, callable $drop): void
    {
        self::assertResettable($database, $environment);

        $drop();
    }
}
