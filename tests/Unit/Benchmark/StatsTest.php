<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Stats;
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

    public function test_p95_uses_the_nearest_rank(): void
    {
        // n = 40: rank ceil(0.95 * 40) = 38
        $this->assertSame(38.0, Stats::nearestRank(range(1, 40), 95));
        // n = 5: rank ceil(4.75) = 5, the maximum
        $this->assertSame(50.0, Stats::nearestRank([10, 50, 20, 40, 30], 95));
        // n = 20: rank 19
        $this->assertSame(19.0, Stats::nearestRank(array_reverse(range(1, 20)), 95));
    }

    public function test_latency_summary(): void
    {
        $summary = Stats::latency([1.0, 2.0, 3.0, 4.0]);

        $this->assertSame(['samples' => 4, 'p50_ms' => 2.5, 'p95_ms' => 4.0, 'mean_ms' => 2.5, 'min_ms' => 1.0, 'max_ms' => 4.0], $summary);
    }
}
