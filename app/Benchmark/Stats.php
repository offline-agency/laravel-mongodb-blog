<?php

namespace App\Benchmark;

/**
 * Summary statistics of a sample.
 *
 * p50 is the median: the middle value, or the mean of the two middle values for an even count.
 * p95 and p99 use the nearest-rank method: the value at rank ceil(p/100 * n) of the sorted sample.
 * The standard deviation is the sample standard deviation (n - 1). Operations per second are
 * 1000 / mean latency: the throughput of one client issuing the operation back to back.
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
     * @param  list<float|int>  $values
     */
    public static function standardDeviation(array $values): float
    {
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }
        $mean = array_sum($values) / $n;

        return sqrt(array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $values)) / ($n - 1));
    }

    /**
     * @param  list<float>  $milliseconds
     * @return array{samples: int, p50_ms: float, p95_ms: float, p99_ms: float, mean_ms: float, stddev_ms: float, min_ms: float, max_ms: float, total_ms: float, ops_per_s: float}
     */
    public static function latency(array $milliseconds): array
    {
        if ($milliseconds === []) {
            throw new \InvalidArgumentException('No samples: a latency summary needs at least one measurement.');
        }
        $mean = array_sum($milliseconds) / count($milliseconds);

        return [
            'samples' => count($milliseconds),
            'p50_ms' => round(self::median($milliseconds), 3),
            'p95_ms' => round(self::nearestRank($milliseconds, 95), 3),
            'p99_ms' => round(self::nearestRank($milliseconds, 99), 3),
            'mean_ms' => round($mean, 3),
            'stddev_ms' => round(self::standardDeviation($milliseconds), 3),
            'min_ms' => round(min($milliseconds), 3),
            'max_ms' => round(max($milliseconds), 3),
            'total_ms' => round(array_sum($milliseconds), 3),
            'ops_per_s' => $mean > 0 ? round(1000 / $mean, 1) : 0.0,
        ];
    }

    /**
     * @param  list<int>  $bytes
     * @return array{p50_kib: float, max_kib: float}
     */
    public static function memory(array $bytes): array
    {
        return [
            'p50_kib' => round(self::median($bytes) / 1024, 1),
            'max_kib' => round(($bytes === [] ? 0 : max($bytes)) / 1024, 1),
        ];
    }
}
