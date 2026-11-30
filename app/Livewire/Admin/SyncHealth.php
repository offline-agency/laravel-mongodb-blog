<?php

namespace App\Livewire\Admin;

use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\Desk;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use Livewire\Component;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Runs the laravel-mongo-auto-sync 4.0 maintenance commands from the admin panel.
 * The page analyses the links when it opens (reads only), so it starts with an answer.
 */
class SyncHealth extends Component
{
    /**
     * The models that declare relationships, in the order the map shows them.
     *
     * @var list<class-string<MDModel>>
     */
    private const MODELS = [Article::class, Category::class, Author::class, Desk::class];

    /**
     * The only commands this page can run, with their fixed arguments.
     */
    private const COMMANDS = [
        'check-config' => ['mongo-sync:check-config', []],
        'analyse' => ['mongo-sync:analyse', []],
        'fix' => ['mongo-sync:analyse', ['--fix' => true]],
        'sync-articles' => ['mongo-sync:sync-collection', ['model' => Article::class]],
        'sync-categories' => ['mongo-sync:sync-collection', ['model' => Category::class]],
        'sync-authors' => ['mongo-sync:sync-collection', ['model' => Author::class]],
        'sync-desks' => ['mongo-sync:sync-collection', ['model' => Desk::class]],
    ];

    public ?string $ran = null;

    public ?int $exitCode = null;

    public string $output = '';

    public ?int $durationMs = null;

    /**
     * Counts from the last analysis (analyse or analyse --fix), null before the first one.
     *
     * @var array{anomalies: int, errors: int, repairs: int}|null
     */
    public ?array $summary = null;

    public ?string $analysedAt = null;

    public function mount(): void
    {
        $this->run('analyse');
    }

    public function run(string $action): void
    {
        abort_unless(array_key_exists($action, self::COMMANDS) || $action === 'work', 404);

        // the worker of the sync queue: re-sync and repair queue their jobs there, even in synchronous mode
        [$command, $parameters] = $action === 'work'
            ? ['queue:work', ['connection' => self::syncQueueConnection(), '--stop-when-empty' => true, '--max-time' => 30]]
            : self::COMMANDS[$action];

        $started = hrtime(true);
        $this->exitCode = Artisan::call($command, $parameters);
        $this->durationMs = (int) round((hrtime(true) - $started) / 1e6);
        $this->output = trim(Artisan::output());
        $this->ran = trim($command.' '.implode(' ', array_map(
            fn ($key, $value) => is_bool($value) ? $key : ($key === 'connection' ? $value : (str_starts_with((string) $key, '--') ? $key.'=' : '').'"'.$value.'"'),
            array_keys($parameters),
            $parameters,
        )));

        if ($command === 'mongo-sync:analyse') {
            $this->summary = self::parseSummary($this->output);
            $this->analysedAt = now()->format('H:i:s');
        }
    }

    /**
     * The queue connection SyncTargetJob is dispatched to (SyncTargetJob::dispatchFor()).
     */
    private static function syncQueueConnection(): string
    {
        return (string) (config('laravel-mongo-auto-sync.queue_connection') ?: config('queue.default'));
    }

    /**
     * "Analysis finished: 2 anomalies, 0 errors, 1 repair jobs dispatched." -> the three counts.
     *
     * @return array{anomalies: int, errors: int, repairs: int}|null
     */
    private static function parseSummary(string $output): ?array
    {
        if (preg_match('/Analysis finished: (\d+) anomal\w*, (\d+) errors?, (\d+) repair/', $output, $match) !== 1) {
            return null;
        }

        return ['anomalies' => (int) $match[1], 'errors' => (int) $match[2], 'repairs' => (int) $match[3]];
    }

    /**
     * Every relationship of the blog models: where the copy is kept, and whether the analyser checks it.
     *
     * @return list<array{model: string, documents: int, relations: list<array{method: string, type: string, kept: string, checked: bool}>}>
     */
    private function relationshipMap(): array
    {
        $map = [];
        foreach (self::MODELS as $class) {
            $model = new $class;
            $relations = [];
            foreach ($model->getMongoRelation() as $method => $relation) {
                $type = (string) $relation['type'];
                if (SyncHelper::hasTarget($relation)) {
                    $kept = class_basename((string) $relation['modelTarget']).'.'.$relation['methodOnTarget'].' ('.($relation['typeOnTarget'] ?? 'EmbedsMany').')';
                } elseif (SyncHelper::is_HM($type) || SyncHelper::is_HO($type)) {
                    $kept = (new $relation['model'])->getTable().' collection, by '.$relation['foreignKey'];
                } else {
                    $kept = 'inside the '.class_basename($class).' only';
                }
                $relations[] = ['method' => (string) $method, 'type' => $type, 'kept' => $kept, 'checked' => SyncHelper::hasTarget($relation)];
            }
            $map[] = ['model' => class_basename($class), 'documents' => $class::count(), 'relations' => $relations];
        }

        return $map;
    }

    /**
     * The SyncTargetJob backlog, read from the queue collections when the sync queue is the MongoDB driver.
     *
     * @return array{connection: string, readable: bool, pending: int, reserved: int, failed: int, oldest: string|null}
     */
    private function queueStatus(): array
    {
        $connection = self::syncQueueConnection();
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
            'pending' => $jobs->countDocuments($isSyncJob + ['reserved' => ['$ne' => 1]]),
            'reserved' => $jobs->countDocuments($isSyncJob + ['reserved' => 1]),
            'failed' => $database->selectCollection((string) config('queue.failed.table', 'failed_jobs'))->countDocuments($isSyncJob),
            'oldest' => isset($oldest['created_at']) ? CarbonImmutable::createFromTimestamp((int) $oldest['created_at'])->diffForHumans() : null,
        ];
    }

    public function render()
    {
        return view('livewire.admin.sync-health', [
            'backgroundSync' => (bool) config('laravel-mongo-auto-sync.use_background_sync'),
            'queueConnection' => config('laravel-mongo-auto-sync.queue_connection') ?? config('queue.default'),
            'queueName' => config('laravel-mongo-auto-sync.queue_name') ?? 'default',
            'map' => $this->relationshipMap(),
            'queue' => $this->queueStatus(),
        ]);
    }
}
