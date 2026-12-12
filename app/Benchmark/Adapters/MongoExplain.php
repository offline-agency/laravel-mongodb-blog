<?php

namespace App\Benchmark\Adapters;

use MongoDB\Database;

/**
 * Runs `explain` (executionStats) on a find command and reduces the winning plan to what the report
 * needs: the indexes used, whether a collection scan happened, documents examined and returned.
 */
final class MongoExplain
{
    /**
     * @param  array<string, mixed>  $filter
     * @param  array<string, mixed>  $options  sort, skip, limit
     * @return array{indexes: list<string>, full_scan: bool, examined: int|null, returned: int|null}
     */
    public static function run(Database $database, string $collection, array $filter, array $options): array
    {
        $result = $database->command([
            'explain' => ['find' => $collection, 'filter' => (object) $filter] + $options,
            'verbosity' => 'executionStats',
        ], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])->toArray()[0];

        $stages = [];
        self::collect($result['queryPlanner']['winningPlan'], $stages);

        return [
            'indexes' => array_values(array_unique(array_filter(array_column($stages, 'indexName')))),
            'full_scan' => in_array('COLLSCAN', array_column($stages, 'stage'), true),
            'examined' => (int) $result['executionStats']['totalDocsExamined'],
            'returned' => (int) $result['executionStats']['nReturned'],
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<array<string, mixed>>  $stages
     */
    private static function collect(array $plan, array &$stages): void
    {
        if (isset($plan['stage'])) {
            $stages[] = $plan;
        }
        foreach ($plan as $value) {
            if (is_array($value)) {
                self::collect($value, $stages);
            }
        }
    }
}
