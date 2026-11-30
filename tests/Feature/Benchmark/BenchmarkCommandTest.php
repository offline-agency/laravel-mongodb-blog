<?php

namespace Tests\Feature\Benchmark;

use App\Models\Category;
use Tests\Concerns\SeedsBlog;
use Tests\TestCase;

class BenchmarkCommandTest extends TestCase
{
    use SeedsBlog;

    public function test_it_refuses_the_test_database_as_a_target_and_leaves_it_untouched(): void
    {
        $this->seedCategory('Travel');
        config(['benchmark.mongodb.autosync_database' => 'blog_testing']);

        $this->artisan('blog:benchmark', ['--profile' => 'smoke'])
            ->expectsOutputToContain('Refusing to use "blog_testing"')
            ->assertExitCode(2);

        $this->assertSame(1, Category::count());
    }

    public function test_it_refuses_a_name_outside_the_benchmark_prefix(): void
    {
        config(['benchmark.mysql.database' => 'contest_live']);

        $this->artisan('blog:benchmark')
            ->expectsOutputToContain('must match blog_bench[_suffix]')
            ->assertExitCode(2);
    }

    public function test_it_rejects_an_unknown_profile_and_a_bad_seed(): void
    {
        $this->artisan('blog:benchmark', ['--profile' => 'huge'])->assertExitCode(2);
        $this->artisan('blog:benchmark', ['--seed' => '-1'])->assertExitCode(2);
    }

    /**
     * The whole smoke profile against MongoDB and MySQL, as the "Benchmark smoke" CI job runs it:
     * every adapter, every operation, the equivalence and integrity checks and both reports.
     */
    public function test_a_failing_run_is_reported_and_exits_with_failure(): void
    {
        config(['database.connections.benchmark_mysql.port' => 1]); // nothing listens there

        $this->artisan('blog:benchmark', ['--profile' => 'smoke', '--output' => sys_get_temp_dir().'/blog-benchmark-failed.json'])
            ->expectsOutputToContain('Benchmark failed:')
            ->assertExitCode(1);
    }

    public function test_the_smoke_profile_runs_every_implementation_and_writes_both_reports(): void
    {
        // two scales: the adapters are set up twice, as in the full profile
        config(['benchmark.profiles.smoke.scales' => [['categories' => 6, 'links' => 2], ['categories' => 6, 'links' => 1]]]);
        $output = sys_get_temp_dir().'/blog-benchmark-'.bin2hex(random_bytes(4)).'/smoke.json';

        $this->artisan('blog:benchmark', ['--profile' => 'smoke', '--seed' => '42', '--output' => $output])
            ->expectsOutputToContain('passed')
            ->assertExitCode(0);

        $report = json_decode((string) file_get_contents($output), true);
        $this->assertSame('passed', $report['status']);
        $this->assertSame(['mongodb_autosync', 'mongodb_manual', 'mysql'], array_keys($report['adapters']));
        foreach ($report['scales'] as $scale) {
            $this->assertCount(6, $scale['operations']);
            foreach ($scale['operations'] as $byAdapter) {
                foreach ($byAdapter as $result) {
                    $this->assertGreaterThan(0, $result['samples']);
                    $this->assertGreaterThan(0, $result['p50_ms']);
                }
            }
        }
        $this->assertStringContainsString('| Operation |', (string) file_get_contents(preg_replace('/\.json$/', '.md', $output)));
    }
}
