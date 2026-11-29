<?php

namespace App\Benchmark;

/**
 * Summary statistics of a sample.
 *
 * p50 is the median: the middle value, or the mean of the two middle values for an even count.
 * p95 uses the nearest-rank method: the value at rank ceil(0.95 * n) of the sorted sample.
 */
final class Stats
{
    /**
     * @param  list<float|int>  $values
     */
    public static function median(array $values): float
    {
        $n = count($values);
        if ($n === 0) {
            return NAN;
        }
        sort($values);
        $middle = intdiv($n, 2);

        return $n % 2 === 1 ? (float) $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * @param  list<float|int>  $values
     */
    public static function nearestRank(array $values, float $percentile): float
    {
        $n = count($values);
        if ($n === 0) {
            return NAN;
        }
        sort($values);
        $rank = max(1, (int) ceil($percentile / 100 * $n));

        return (float) $values[$rank - 1];
    }

    /**
     * @param  list<float>  $milliseconds
     * @return array{samples: int, p50_ms: float, p95_ms: float, mean_ms: float, min_ms: float, max_ms: float}
     */
    public static function latency(array $milliseconds): array
    {
        return [
            'samples' => count($milliseconds),
            'p50_ms' => round(self::median($milliseconds), 3),
            'p95_ms' => round(self::nearestRank($milliseconds, 95), 3),
            'mean_ms' => round(array_sum($milliseconds) / max(1, count($milliseconds)), 3),
            'min_ms' => round(min($milliseconds), 3),
            'max_ms' => round(max($milliseconds), 3),
        ];
    }
}
