<?php

namespace App\Benchmark;

use MongoDB\BSON\ObjectId;
use MongoDB\Database;

/**
 * The run time of every queued job, written by the worker process (blog:benchmark-worker) into the
 * benchmark database once the job is over, and read by the benchmark process. Wall-clock times
 * (microtime) are comparable because both processes run on the same machine; the duration comes
 * from the worker's monotonic clock and covers the job's handle() only.
 */
final class JobTimings
{
    public const COLLECTION = 'benchmark_job_timings';

    public static function record(Database $database, string $jobId, string $name, float $finishedAt, float $durationMs, ?string $error = null): void
    {
        $database->selectCollection(self::COLLECTION)->insertOne([
            '_id' => new ObjectId,
            'job_id' => $jobId,
            'name' => $name,
            'finished_at' => $finishedAt,
            'duration_ms' => round($durationMs, 3),
            'failed' => $error !== null,
            'error' => $error,
        ]);
    }

    /**
     * @return list<array{job_id: string, finished_at: float, duration_ms: float, failed: bool, error: string|null}>
     */
    public static function finished(Database $database): array
    {
        $timings = [];
        foreach ($database->selectCollection(self::COLLECTION)->find([], ['typeMap' => ['root' => 'array']]) as $record) {
            $timings[] = [
                'job_id' => (string) $record['job_id'],
                'finished_at' => (float) $record['finished_at'],
                'duration_ms' => (float) $record['duration_ms'],
                'failed' => (bool) $record['failed'],
                'error' => $record['error'],
            ];
        }

        return $timings;
    }

    public static function reset(Database $database): void
    {
        $database->selectCollection(self::COLLECTION)->deleteMany([]);
    }
}
