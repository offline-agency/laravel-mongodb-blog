<?php

namespace App\Benchmark;

use InvalidArgumentException;

/**
 * Validates the benchmark databases before anything connects, seeds or drops.
 */
final class Targets
{
    public const PATTERN = '/^blog_bench(_[a-z0-9]+)*$/';

    public function __construct(
        public readonly string $autosyncDatabase,
        public readonly string $manualDatabase,
        public readonly string $mysqlDatabase,
    ) {}

    /**
     * @param  list<string>  $protected  databases that must never be a target (demo, tests)
     */
    public static function validated(string $autosync, string $manual, string $mysql, array $protected): self
    {
        foreach (['MongoDB (AutoSync)' => $autosync, 'MongoDB (manual)' => $manual, 'MySQL' => $mysql] as $label => $name) {
            if (preg_match(self::PATTERN, $name) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'Refusing to use "%s" as the %s benchmark database: the name must match blog_bench[_suffix].',
                    $name,
                    $label,
                ));
            }
            if (in_array($name, $protected, true)) {
                throw new InvalidArgumentException(sprintf('Refusing to use "%s" as the %s benchmark database: it is the demo or the test database.', $name, $label));
            }
        }

        if ($autosync === $manual) {
            throw new InvalidArgumentException(sprintf('The two MongoDB benchmark targets must be different databases, both are "%s".', $autosync));
        }

        return new self($autosync, $manual, $mysql);
    }

    /**
     * The last check before a destructive call: the connection must point at the validated name.
     */
    public static function assertConnected(string $expected, string $actual): void
    {
        if ($expected !== $actual || preg_match(self::PATTERN, $actual) !== 1) {
            throw new InvalidArgumentException(sprintf('Refusing to reset "%s": the benchmark expected "%s".', $actual, $expected));
        }
    }
}
