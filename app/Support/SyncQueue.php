<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;

/**
 * The SyncTargetJob backlog of laravel-mongo-auto-sync, read from the queue collections when the
 * sync queue uses the MongoDB driver (Sync health and the dashboard).
 */
final class SyncQueue
{
    /**
     * The queue connection SyncTargetJob is dispatched to (SyncTargetJob::dispatchFor()).
     */
    public static function connection(): string
    {
        return (string) (config('laravel-mongo-auto-sync.queue_connection') ?: config('queue.default'));
    }

    /**
     * @return array{connection: string, readable: bool, pending: int, reserved: int, failed: int, oldest: string|null}
     */
    public static function status(): array
    {
        $connection = self::connection();
        $status = ['connection' => $connection, 'readable' => false, 'pending' => 0, 'reserved' => 0, 'failed' => 0, 'oldest' => null];
        if (config("queue.connections.$connection.driver") !== 'mongodb') {
            return $status;
        }

        $database = DB::connection((string) config("queue.connections.$connection.connection", 'mongodb'))->getDatabase();
        $isSyncJob = ['payload' => ['$regex' => preg_quote(class_basename(SyncTargetJob::class))]];
        $jobs = $database->selectCollection((string) config("queue.connections.$connection.collection", 'jobs'));
        $oldest = $jobs->findOne($isSyncJob, ['sort' => ['created_at' => 1], 'projection' => ['created_at' => 1]]);

        return [
            ...$status,
            'readable' => true,
            // laravel-mongodb's MongoQueue reserves a job by setting reserved to 1
            'pending' => $jobs->countDocuments($isSyncJob + ['reserved' => ['$ne' => 1]]),
            'reserved' => $jobs->countDocuments($isSyncJob + ['reserved' => 1]),
            'failed' => $database->selectCollection((string) config('queue.failed.table', 'failed_jobs'))->countDocuments($isSyncJob),
            'oldest' => isset($oldest['created_at']) ? CarbonImmutable::createFromTimestamp((int) $oldest['created_at'])->diffForHumans() : null,
        ];
    }
}
