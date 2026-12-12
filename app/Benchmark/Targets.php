<?php

namespace App\Benchmark;

use InvalidArgumentException;

/**
 * Validates the benchmark databases before anything connects, seeds or drops.
 */
final class Targets
{
    public const PATTERN = '/^blog_bench(_[a-z0-9]+)*$/';

    /**
     * @param  array<string, string>  $mongodb  role => database
     */
    public function __construct(
        public readonly array $mongodb,
        public readonly string $mysqlDatabase,
    ) {}

    /**
     * @param  array<string, string>  $mongodb  role (autosync, queue, manual, plain) => database name
     * @param  list<string>  $protected  databases that must never be a target (demo, tests)
     */
    public static function validated(array $mongodb, string $mysql, array $protected): self
    {
        $labels = [];
        foreach ($mongodb as $role => $name) {
            $labels["MongoDB ($role)"] = $name;
        }
        $labels['MySQL'] = $mysql;

        foreach ($labels as $label => $name) {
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

        $shared = array_filter(array_count_values($mongodb), fn (int $count) => $count > 1);
        if ($shared !== []) {
            throw new InvalidArgumentException(sprintf('The MongoDB benchmark targets must be different databases, "%s" is used more than once.', array_key_first($shared)));
        }

        return new self($mongodb, $mysql);
    }

    public function mongodb(string $role): string
    {
        return $this->mongodb[$role];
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
