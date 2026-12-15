<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Stats;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class StatsTest extends TestCase
{
    public function test_median_of_odd_and_even_samples(): void
    {
        $this->assertSame(3.0, Stats::median([5, 1, 3]));
        $this->assertSame(2.5, Stats::median([4, 1, 3, 2]));
        $this->assertSame(7.0, Stats::median([7]));
    }

    public function test_no_sample_gives_nan(): void
    {
        $this->assertNan(Stats::median([]));
        $this->assertNan(Stats::nearestRank([], 95));
    }

    public function test_percentiles_use_the_nearest_rank(): void
    {
        // n = 40: rank ceil(0.95 * 40) = 38
        $this->assertSame(38.0, Stats::nearestRank(range(1, 40), 95));
        // n = 5: rank ceil(4.75) = 5, the maximum
        $this->assertSame(50.0, Stats::nearestRank([10, 50, 20, 40, 30], 95));
        // n = 20: rank 19
        $this->assertSame(19.0, Stats::nearestRank(array_reverse(range(1, 20)), 95));
        // n = 1000: p99 is rank 990
        $this->assertSame(990.0, Stats::nearestRank(range(1, 1000), 99));
        // p0 is the minimum, never rank 0
        $this->assertSame(1.0, Stats::nearestRank([3, 1, 2], 0));
    }

    public function test_the_standard_deviation_is_the_sample_one(): void
    {
        $this->assertSame(0.0, Stats::standardDeviation([]));
        $this->assertSame(0.0, Stats::standardDeviation([4]));
        // mean 5, squared deviations 32, n - 1 = 7
        $this->assertEqualsWithDelta(sqrt(32 / 7), Stats::standardDeviation([2, 4, 4, 4, 5, 5, 7, 9]), 1e-12);
    }

    public function test_latency_summary(): void
    {
        $this->assertSame([
            'samples' => 4,
            'p50_ms' => 2.5,
            'p95_ms' => 4.0,
            'p99_ms' => 4.0,
            'mean_ms' => 2.5,
            'stddev_ms' => 1.291,
            'min_ms' => 1.0,
            'max_ms' => 4.0,
            'total_ms' => 10.0,
            'ops_per_s' => 400.0,
        ], Stats::latency([1.0, 2.0, 3.0, 4.0]));
    }

    public function test_a_zero_mean_gives_zero_operations_per_second(): void
    {
        $this->assertSame(0.0, Stats::latency([0.0, 0.0])['ops_per_s']);
    }

    public function test_a_latency_summary_needs_a_sample(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Stats::latency([]);
    }

    public function test_memory_summary_in_kib(): void
    {
        $this->assertSame(['p50_kib' => 2.0, 'max_kib' => 10.0], Stats::memory([1024, 2048, 10240]));
        $this->assertSame(0.0, Stats::memory([])['max_kib']);
    }
}
