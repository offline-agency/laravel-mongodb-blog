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
}
