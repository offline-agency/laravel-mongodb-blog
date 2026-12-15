<?php

namespace Tests\Feature\Benchmark;

use App\Benchmark\Runner;
use App\Console\Commands\BlogBenchmark;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsBlog;
use Illuminate\Filesystem\Filesystem;
use Tests\TestCase;

/**
 * blog:benchmark end to end, on the default blog_bench* databases, as the CI job runs it.
 */
class BenchmarkCommandTest extends TestCase
{
    use SeedsBlog;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/blog-benchmark-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function unsafeTargets(): array
    {
        return [
            'test database as the AutoSync target' => ['benchmark.mongodb.autosync_database', 'blog_testing', 'Refusing to use "blog_testing"'],
            'demo database as the queue target' => ['benchmark.mongodb.queue_database', 'blog', 'Refusing to use "blog"'],
            'test database as the manual target' => ['benchmark.mongodb.manual_database', 'blog_testing', 'Refusing to use "blog_testing"'],
            'test database as the plain target' => ['benchmark.mongodb.plain_database', 'blog_testing', 'Refusing to use "blog_testing"'],
            'name outside the prefix' => ['benchmark.mysql.database', 'contest_live', 'must match blog_bench[_suffix]'],
            'two roles on one database' => ['benchmark.mongodb.plain_database', 'blog_bench_manual', 'must be different databases'],
            'the configured demo database' => ['database.connections.mongodb.database', 'blog_bench_autosync', 'it is the demo or the test database'],
        ];
    }

    #[DataProvider('unsafeTargets')]
    public function test_unsafe_targets_are_refused_before_anything_connects(string $key, string $value, string $message): void
    {
        $this->seedCategory('Travel');
        // nothing listens on these ports: a connection attempt would fail with another message
        config([
            $key => $value,
            'benchmark.mongodb.port' => 1,
            'database.connections.benchmark_mysql.port' => 1,
        ]);

        $this->artisan('blog:benchmark', ['--profile' => 'ci', '--output' => $this->directory.'/refused.json'])
            ->expectsOutputToContain($message)
            ->assertExitCode(2);

        $this->assertFileDoesNotExist($this->directory.'/refused.json');
        config(['database.connections.mongodb.database' => 'blog_testing']);
        DB::purge('mongodb');
        $this->assertSame(1, Category::count());
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function invalidOptions(): array
    {
        return [
            'unknown profile' => [['--profile' => 'huge'], 'Unknown profile "huge": use ci, smoke, medium, large, full.'],
            'negative seed' => [['--seed' => '-1'], '--seed must be a non-negative integer.'],
            'zero repetitions' => [['--repeat' => '0'], '--repeat must be a positive integer.'],
            'non-numeric repetitions' => [['--repeat' => 'x'], '--repeat must be a positive integer.'],
            'unknown durability' => [['--durability' => 'fsync'], '--durability must be default or journaled.'],
            'unknown link order' => [['--link-order' => 'loose'], '--link-order must be strict or unordered.'],
        ];
    }

    /**
     * @param  array<string, string>  $options
     */
    #[DataProvider('invalidOptions')]
    public function test_invalid_options_are_rejected(array $options, string $message): void
    {
        $this->artisan('blog:benchmark', $options + ['--profile' => 'ci'])
            ->expectsOutputToContain($message)
            ->assertExitCode(2);
    }

    public function test_the_journal_option_is_added_to_the_connection_options_only_when_asked(): void
    {
        config(['benchmark.mongodb.journal' => false]);
        $this->assertSame(['appname' => 'x'], BlogBenchmark::journal(['appname' => 'x', 'journal' => true]));
        $this->assertSame([], BlogBenchmark::journal());

        config(['benchmark.mongodb.journal' => true]);
        $this->assertSame(['appname' => 'x', 'journal' => true], BlogBenchmark::journal(['appname' => 'x', 'journal' => false]));
    }

    public function test_a_failing_database_is_reported_and_exits_with_failure(): void
    {
        config(['database.connections.benchmark_mysql.port' => 1]); // nothing listens there

        $this->artisan('blog:benchmark', ['--profile' => 'ci', '--output' => $this->directory.'/failed.json'])
            ->expectsOutputToContain('Benchmark failed:')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($this->directory.'/failed.json');
    }

    public function test_a_worker_that_stops_fails_the_run_and_its_output_is_shown(): void
    {
        // the worker process reads its environment: with the queue database as its demo database, it refuses to start
        $saved = [getenv('MONGO_DATABASE'), $_ENV['MONGO_DATABASE'] ?? null, $_SERVER['MONGO_DATABASE'] ?? null];
        putenv('MONGO_DATABASE=blog_bench_queue');
        $_ENV['MONGO_DATABASE'] = $_SERVER['MONGO_DATABASE'] = 'blog_bench_queue';
        try {
            $this->artisan('blog:benchmark', ['--profile' => 'ci', '--output' => $this->directory.'/stopped.json'])
                ->expectsOutputToContain('the queue worker stopped')
                ->expectsOutputToContain('Worker output: Refusing to work on "blog_bench_queue"')
                ->assertExitCode(1);
        } finally {
            putenv('MONGO_DATABASE='.$saved[0]);
            $_ENV['MONGO_DATABASE'] = $saved[1];
            $_SERVER['MONGO_DATABASE'] = $saved[2];
        }
        $this->assertFileDoesNotExist($this->directory.'/stopped.json');
    }

    /**
     * The ci profile against MongoDB and MySQL: five implementations, fourteen operations, the equivalence and
     * integrity checks, the four files; then nothing is left in the queue and no other database was touched.
     */
    public function test_the_ci_profile_runs_every_implementation_and_touches_only_its_own_databases(): void
    {
        $this->seedCategory('Travel');
        $client = DB::connection('mongodb')->getClient();
        $sentinel = $client->selectDatabase('blog_bench_sentinel');
        $sentinel->drop();
        $sentinel->selectCollection('articles')->insertOne(['kept' => true]);
        $output = $this->directory.'/ci.json';

        try {
            // laravel-mongo-auto-sync v4.1.0 may move a copy to the end of an EmbedsMany list: links are compared
            // unordered and the order-only differences counted, as in the published runs
            $this->artisan('blog:benchmark', ['--profile' => 'ci', '--seed' => '42', '--link-order' => 'unordered', '--output' => $output])
                ->expectsOutputToContain('Benchmark passed')
                ->assertExitCode(0);

            // databases that are not targets are untouched: the sentinel, the test database
            $this->assertSame(1, $sentinel->selectCollection('articles')->countDocuments(['kept' => true]));
        } finally {
            $sentinel->drop();
        }
        config(['database.connections.mongodb.database' => 'blog_testing']);
        DB::purge('mongodb');
        $this->assertSame(1, Category::count());
        $this->assertSame(['categories'], array_values(array_filter(
            iterator_to_array($client->selectDatabase('blog_testing')->listCollectionNames()),
            fn (string $name) => $name !== 'counters',
        )));

        // zero leftover work: no queued, failed or unread job
        $queue = $client->selectDatabase('blog_bench_queue');
        $this->assertSame(0, $queue->selectCollection('jobs')->countDocuments());
        $this->assertSame(0, $queue->selectCollection('failed_jobs')->countDocuments());
        $this->assertSame(0, $queue->selectCollection('benchmark_job_timings')->countDocuments());
        // every target holds the scale's data
        foreach (['blog_bench_autosync', 'blog_bench_queue', 'blog_bench_manual', 'blog_bench_plain'] as $database) {
            $this->assertSame(6, $client->selectDatabase($database)->selectCollection('categories')->countDocuments(), $database);
        }

        $report = json_decode((string) file_get_contents($output), true);
        $this->assertSame(2, $report['schema']);
        $this->assertSame('passed', $report['status']);
        $this->assertSame(0, $report['errors']);
        $this->assertSame(0, $report['timeouts']);
        $this->assertSame('default', $report['durability']);
        $this->assertSame('unordered', $report['link_order']);
        $this->assertSame('php artisan blog:benchmark --profile=ci --seed=42 --repeat=1 --durability=default --link-order=unordered', $report['command']);
        $this->assertSame(BlogBenchmark::ADAPTERS, array_keys($report['adapters']));
        $this->assertSame(['innodb_flush_log_at_trx_commit', 'sync_binlog', 'log_bin'], array_keys($report['adapters']['mysql']['durability']));
        foreach (['mongodb_referenced', 'mongodb_autosync', 'mongodb_autosync_queue', 'mongodb_manual'] as $name) {
            $this->assertSame('none set', $report['adapters'][$name]['client_write_concern'], $name);
        }
        $this->assertCount(1, $report['scales']);
        $scale = $report['scales'][0];
        $this->assertSame(Runner::OPERATIONS, array_keys($scale['operations']));
        foreach ($scale['operations'] as $operation => $byAdapter) {
            $this->assertSame(BlogBenchmark::ADAPTERS, array_keys($byAdapter), $operation);
            foreach ($byAdapter as $name => $result) {
                $this->assertSame(5, $result['samples']);
                $this->assertGreaterThan(0, $result['p50_ms']);
                $this->assertGreaterThan(0, $result['db_commands']['per_call_p50'], "$operation $name");
            }
            $queued = $byAdapter['mongodb_autosync_queue']['queued'] ?? null;
            if (in_array($operation, Runner::READS, true)) {
                $this->assertNull($queued);
            } else {
                $this->assertGreaterThanOrEqual(1, $queued['jobs_per_call_p50'], $operation);
                // consistent once the worker is done: never before the response
                $this->assertGreaterThan($byAdapter['mongodb_autosync_queue']['min_ms'], $queued['consistency']['p50_ms'], $operation);
            }
        }
        foreach ($scale['plans'] as $plans) {
            $this->assertSame(BlogBenchmark::ADAPTERS, array_keys($plans));
            $this->assertNotContains(true, array_column($plans, 'full_scan'));
        }
        $this->assertSame('unordered', $scale['link_order']['policy']);
        $this->assertSame(BlogBenchmark::ADAPTERS, array_keys($scale['link_order']['order_only_differences']));
        // only the package can change the order: MySQL, the references and the hand-written copies keep it
        foreach (['mysql', 'mongodb_referenced', 'mongodb_manual'] as $name) {
            $this->assertSame(0, $scale['link_order']['order_only_differences'][$name], $name);
        }

        foreach (['csv', 'md', 'svg'] as $extension) {
            $this->assertFileExists("$this->directory/ci.$extension");
        }
        $this->assertStringContainsString('| Operation |', (string) file_get_contents("$this->directory/ci.md"));
        $this->assertCount(1 + 14 * 5, file("$this->directory/ci.csv"));

        // the files rebuilt from the JSON alone are byte for byte the ones the run wrote
        $this->artisan('blog:benchmark-report', ['json' => $output, '--output' => $this->directory.'/rebuilt/nested'])->assertExitCode(0);
        foreach (['csv', 'md', 'svg'] as $extension) {
            $this->assertFileEquals("$this->directory/ci.$extension", "$this->directory/rebuilt/nested/ci.$extension", $extension);
        }

        // the same seed again, waiting for the journal (from the configuration) and accepting another link order:
        // same data, same order of operations
        config(['benchmark.mongodb.journal' => true]);
        $journaled = $this->directory.'/journaled.json';
        $this->artisan('blog:benchmark', ['--profile' => 'ci', '--seed' => '42', '--link-order' => 'unordered', '--output' => $journaled])
            ->assertExitCode(0);
        $second = json_decode((string) file_get_contents($journaled), true);
        $this->assertSame('journaled', $second['durability']);
        $this->assertSame('unordered', $second['link_order']);
        $this->assertSame('php artisan blog:benchmark --profile=ci --seed=42 --repeat=1 --durability=journaled --link-order=unordered', $second['command']);
        $this->assertSame($scale['operation_order'], $second['scales'][0]['operation_order']);
        foreach (['mongodb_referenced', 'mongodb_autosync', 'mongodb_autosync_queue', 'mongodb_manual'] as $name) {
            $this->assertSame(['j' => true], $second['adapters'][$name]['client_write_concern'], $name);
        }
        $this->assertSame('unordered', $second['scales'][0]['link_order']['policy']);
        $this->assertStringContainsString('Link order: checked as unordered', (string) file_get_contents("$this->directory/journaled.md"));
    }
}
