<?php

namespace Tests\Feature\Benchmark;

use App\Benchmark\Adapters\AutoSyncAdapter;
use App\Benchmark\Adapters\QueuedAutoSyncAdapter;
use App\Benchmark\Fixtures;
use App\Benchmark\JobTimings;
use App\Console\Commands\BlogBenchmarkWorker;
use App\Services\ArticleWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use MongoDB\Database;
use RuntimeException;
use Tests\TestCase;

/**
 * The queued AutoSync implementation with its worker command, run in this process
 * (blog:benchmark starts the same command in a child process).
 */
class QueuedAutoSyncTest extends TestCase
{
    private const DATABASE = 'blog_bench_queue';

    private bool $workerAlive = true;

    private Fixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        AutoSyncAdapter::forgetActiveConnection();
        $this->fixtures = new Fixtures(42, 60, 6, 2, 1, 5, ['dog.jpeg'], 2, 3);
    }

    private function adapter(float $timeout = 10.0): QueuedAutoSyncAdapter
    {
        $adapter = new QueuedAutoSyncAdapter(
            self::DATABASE, app(ArticleWriter::class),
            (string) config('benchmark.mongodb.host'), (int) config('benchmark.mongodb.port'),
            fn () => $this->workerAlive, $timeout,
        );
        $adapter->setUp($this->fixtures);
        $adapter->activate();

        return $adapter;
    }

    private function database(): Database
    {
        return DB::connection('mongodb')->getDatabase();
    }

    private function work(array $options = []): void
    {
        // the worker process boots with the demo connection, as blog:benchmark starts it
        config(['database.connections.mongodb.database' => 'blog_testing']);
        $this->artisan('blog:benchmark-worker', ['database' => self::DATABASE, '--stop-when-empty' => true] + $options)->assertExitCode(0);
    }

    public function test_a_write_queues_its_sync_and_the_worker_completes_it(): void
    {
        $adapter = $this->adapter();
        $this->assertSame(self::DATABASE, $this->database()->getDatabaseName());
        $this->assertSame(BlogBenchmarkWorker::QUEUE, config('laravel-mongo-auto-sync.queue_name'));

        $startedAt = microtime(true);
        $adapter->createArticle($this->fixtures->workload['create_article'][0]);
        $id = $this->fixtures->articleCount + 1;

        // the response wrote the article; the categories wait for the worker
        $this->assertSame(1, $this->database()->selectCollection('jobs')->countDocuments());
        $this->assertSame([], $adapter->state($id)['copies']);

        $this->work();
        $adapter->activate();
        $settled = $adapter->settle($startedAt);

        $this->assertSame(1, $settled['jobs']);
        $this->assertGreaterThan(0.0, $settled['job_ms']);
        $this->assertGreaterThanOrEqual($settled['job_ms'], $settled['consistent_ms']);
        $this->assertCount(2, $adapter->state($id)['copies']);
        $this->assertSame([], $adapter->integrity());
        // nothing left behind: no job, no timing, no failure
        $this->assertSame(0, $this->database()->selectCollection('jobs')->countDocuments());
        $this->assertSame([], JobTimings::finished($this->database()));
        $this->assertSame(0, $this->database()->selectCollection('failed_jobs')->countDocuments());

        // a call that queued nothing is consistent at once
        $this->assertSame(['consistent_ms' => 0.0, 'jobs' => 0, 'job_ms' => 0.0], $adapter->settle(microtime(true)));
        $this->assertStringContainsString('queue', $adapter->environment()['queue']);
        $this->assertSame('mongodb_autosync_queue', $adapter->name());
        $this->assertStringContainsString('use_background_sync', $adapter->description());

        // set up again: the dispatch listener is registered once, the count starts from zero
        $adapter->setUp($this->fixtures);
        $this->assertSame(['consistent_ms' => 0.0, 'jobs' => 0, 'job_ms' => 0.0], $adapter->settle(microtime(true)));
    }

    public function test_a_job_still_queued_after_the_timeout_fails_the_run(): void
    {
        $adapter = $this->adapter(0.0);
        $adapter->renameArticle($this->fixtures->workload['rename_article'][0]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mongodb_autosync_queue: 0 of 1 queued jobs finished after 0 s.');
        $adapter->settle(microtime(true));
    }

    public function test_a_stopped_worker_fails_the_run(): void
    {
        $adapter = $this->adapter();
        $adapter->deleteArticle($this->fixtures->workload['delete_article'][0]);
        $this->workerAlive = false;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mongodb_autosync_queue: the queue worker stopped.');
        $adapter->settle(microtime(true));
    }

    public function test_a_failed_job_is_recorded_and_fails_the_run(): void
    {
        $adapter = $this->adapter();
        Queue::connection('mongodb')->pushRaw((string) json_encode([
            'uuid' => (string) Str::uuid(),
            'displayName' => 'Broken job',
            'job' => 'Tests\\Missing\\Handler@handle',
            'maxTries' => null,
            'data' => [],
            'attempts' => 0,
        ]), BlogBenchmarkWorker::QUEUE);

        $this->work();
        $adapter->activate();

        $timings = JobTimings::finished($this->database());
        $this->assertCount(1, $timings);
        $this->assertTrue($timings[0]['failed']);
        $this->assertStringContainsString('Tests\\Missing\\Handler', (string) $timings[0]['error']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mongodb_autosync_queue: 1 job(s) failed: ');
        $adapter->settle(microtime(true));
    }

    public function test_the_worker_can_wait_for_the_journal(): void
    {
        $this->work(['--journal' => true]);

        $this->assertTrue(config('database.connections.mongodb.options.journal'));
        $this->assertTrue(DB::connection('mongodb')->getClient()->getWriteConcern()->getJournal());
        $this->assertSame(self::DATABASE, DB::connection('mongodb')->getDatabaseName());
        $this->assertTrue(config('laravel-mongo-auto-sync.use_background_sync'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedDatabases(): array
    {
        return [
            'demo' => ['blog'],
            'tests' => ['blog_testing'],
            'outside the prefix' => ['contest_live'],
            'prefix only' => ['blog_benchmark'],
            'the configured demo database' => ['blog_bench_demo'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedDatabases')]
    public function test_the_worker_refuses_anything_but_a_benchmark_database(string $database): void
    {
        config(['database.connections.mongodb.database' => 'blog_bench_demo']);
        $before = DB::connection('mongodb')->getDatabaseName();

        $this->artisan('blog:benchmark-worker', ['database' => $database, '--stop-when-empty' => true])
            ->expectsOutputToContain("Refusing to work on \"$database\": not a benchmark database.")
            ->assertExitCode(2);

        // nothing was reconfigured
        $this->assertSame($before, DB::connection('mongodb')->getDatabaseName());
        $this->assertFalse((bool) config('laravel-mongo-auto-sync.use_background_sync'));
    }

    public function test_job_timings_round_trip(): void
    {
        $database = DB::connection('mongodb')->getClient()->selectDatabase('blog_bench_queue');
        JobTimings::reset($database);

        JobTimings::record($database, '1', 'SyncTargetJob', 1000.5, 1.23456);
        JobTimings::record($database, '2', 'SyncTargetJob', 1001.0, 2.0, 'boom');

        $this->assertSame([
            ['job_id' => '1', 'finished_at' => 1000.5, 'duration_ms' => 1.235, 'failed' => false, 'error' => null],
            ['job_id' => '2', 'finished_at' => 1001.0, 'duration_ms' => 2.0, 'failed' => true, 'error' => 'boom'],
        ], JobTimings::finished($database));

        JobTimings::reset($database);
        $this->assertSame([], JobTimings::finished($database));
    }
}
