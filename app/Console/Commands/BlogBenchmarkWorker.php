<?php

namespace App\Console\Commands;

use App\Benchmark\JobTimings;
use App\Benchmark\Targets;
use Illuminate\Console\Command;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * The queue worker of the queued AutoSync implementation, started by blog:benchmark in its own
 * process. It runs queue:work on the benchmark database only, and records the run time of every job.
 */
class BlogBenchmarkWorker extends Command
{
    public const QUEUE = 'benchmark_sync';

    protected $signature = 'blog:benchmark-worker
        {database : the queued AutoSync benchmark database (blog_bench[_suffix])}
        {--sleep=0.01 : seconds between two polls of an empty queue}
        {--max-jobs=0 : stop after this many jobs (0 = no limit)}
        {--stop-when-empty : stop when the queue is empty}
        {--journal : MongoDB writes wait for the journal (blog:benchmark --durability=journaled)}';

    protected $description = 'Internal: the queue worker started by blog:benchmark';

    protected $hidden = true;

    public function handle(): int
    {
        $database = (string) $this->argument('database');
        $protected = [(string) config('database.connections.mongodb.database'), 'blog', 'blog_testing'];
        if (preg_match(Targets::PATTERN, $database) !== 1 || in_array($database, $protected, true)) {
            $this->error("Refusing to work on \"$database\": not a benchmark database.");

            return self::INVALID;
        }

        config([
            'database.connections.mongodb.host' => config('benchmark.mongodb.host'),
            'database.connections.mongodb.port' => config('benchmark.mongodb.port'),
            'database.connections.mongodb.dsn' => null,
            'database.connections.mongodb.database' => $database,
            'database.connections.mongodb.options' => $this->option('journal')
                ? ['journal' => true] + (array) config('database.connections.mongodb.options')
                : (array) config('database.connections.mongodb.options'),
            'laravel-mongo-auto-sync.use_background_sync' => true,
            'queue.failed.database' => 'mongodb',
        ]);
        DB::purge('mongodb');
        Targets::assertConnected($database, DB::connection('mongodb')->getDatabaseName());

        $started = [];
        $record = function ($job, ?string $error) use (&$started) {
            $id = (string) $job->getJobId();
            $duration = isset($started[$id]) ? (hrtime(true) - $started[$id]) / 1e6 : 0.0;
            unset($started[$id]);
            JobTimings::record(DB::connection('mongodb')->getDatabase(), $id, $job->resolveName(), microtime(true), $duration, $error);
        };
        Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$started) {
            $started[(string) $event->job->getJobId()] = hrtime(true);
        });
        Event::listen(JobProcessed::class, fn (JobProcessed $event) => $record($event->job, null));
        Event::listen(JobFailed::class, fn (JobFailed $event) => $record($event->job, $event->exception->getMessage()));

        return (int) $this->call('queue:work', [
            'connection' => 'mongodb',
            '--queue' => self::QUEUE,
            '--sleep' => (string) $this->option('sleep'),
            '--tries' => 1,
            '--timeout' => 0,
            '--max-jobs' => (int) $this->option('max-jobs'),
            '--stop-when-empty' => (bool) $this->option('stop-when-empty'),
            '--quiet' => true,
        ]);
    }
}
