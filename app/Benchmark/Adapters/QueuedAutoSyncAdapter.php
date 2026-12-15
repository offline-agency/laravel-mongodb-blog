<?php

namespace App\Benchmark\Adapters;

use App\Benchmark\Fixtures;
use App\Benchmark\JobTimings;
use App\Console\Commands\BlogBenchmarkWorker;
use App\Services\ArticleWriter;
use Closure;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Event;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use RuntimeException;

/**
 * The same blog code with use_background_sync = true: the call writes the article and queues one
 * SyncTargetJob per relationship with targets; a queue worker in another process (blog:benchmark-worker)
 * writes the categories.
 *
 * Three different times are reported, and only the first is the response time:
 * 1. response: the timed call (source write + dispatch);
 * 2. job: the run time of the jobs it queued, measured inside the worker;
 * 3. consistency: from the start of the call until the worker finished the last of those jobs,
 *    after which the stored state is verified like every other implementation's.
 */
final class QueuedAutoSyncAdapter extends AutoSyncAdapter
{
    private int $queued = 0;

    private bool $listening = false;

    /**
     * @param  Closure(): bool  $workerAlive
     */
    public function __construct(
        string $databaseName,
        ArticleWriter $writer,
        string $host,
        int $port,
        private readonly Closure $workerAlive,
        private readonly float $timeoutSeconds = 60.0,
        private readonly int $pollMicroseconds = 200,
    ) {
        parent::__construct($databaseName, $writer, $host, $port);
    }

    public function name(): string
    {
        return 'mongodb_autosync_queue';
    }

    public function description(): string
    {
        return 'MongoDB, laravel-mongo-auto-sync with use_background_sync: the call queues SyncTargetJob, a worker process writes the target copies';
    }

    protected function backgroundSync(): bool
    {
        return true;
    }

    public function activate(): void
    {
        parent::activate();
        config([
            'laravel-mongo-auto-sync.queue_connection' => 'mongodb',
            'laravel-mongo-auto-sync.queue_name' => BlogBenchmarkWorker::QUEUE,
        ]);
    }

    public function setUp(Fixtures $fixtures): void
    {
        parent::setUp($fixtures);
        JobTimings::reset($this->database());
        if (! $this->listening) {
            $this->listening = true;
            Event::listen(JobQueued::class, function (JobQueued $event) {
                if ($event->job instanceof SyncTargetJob) {
                    $this->queued++;
                }
            });
        }
        $this->queued = 0;
    }

    public function settle(float $startedAt): ?array
    {
        $expected = $this->queued;
        $this->queued = 0;
        $deadline = microtime(true) + $this->timeoutSeconds;
        $database = $this->database();

        while (true) {
            $timings = JobTimings::finished($database);
            if (count($timings) >= $expected && $database->selectCollection('jobs')->countDocuments() === 0) {
                break;
            }
            if (microtime(true) > $deadline) {
                throw new RuntimeException(sprintf('%s: %d of %d queued jobs finished after %.0f s.', $this->name(), count($timings), $expected, $this->timeoutSeconds));
            }
            if (! ($this->workerAlive)()) {
                throw new RuntimeException($this->name().': the queue worker stopped.');
            }
            usleep($this->pollMicroseconds);
        }
        JobTimings::reset($database);

        $failed = array_filter($timings, fn (array $timing) => $timing['failed']);
        if ($failed !== []) {
            throw new RuntimeException($this->name().': '.count($failed).' job(s) failed: '.reset($failed)['error']);
        }
        if ($timings === []) {
            return ['consistent_ms' => 0.0, 'jobs' => 0, 'job_ms' => 0.0];
        }

        return [
            'consistent_ms' => round((max(array_column($timings, 'finished_at')) - $startedAt) * 1000, 3),
            'jobs' => count($timings),
            'job_ms' => round(array_sum(array_column($timings, 'duration_ms')), 3),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function environment(): array
    {
        return parent::environment() + [
            'queue' => 'laravel-mongodb queue driver ("jobs" collection of the same database), one blog:benchmark-worker process',
        ];
    }
}
