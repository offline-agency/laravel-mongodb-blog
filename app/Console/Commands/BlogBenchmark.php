<?php

namespace App\Console\Commands;

use App\Benchmark\Adapters\AutoSyncAdapter;
use App\Benchmark\Adapters\ManualMongoAdapter;
use App\Benchmark\Adapters\MySqlAdapter;
use App\Benchmark\Adapters\PlainMongoAdapter;
use App\Benchmark\Adapters\QueuedAutoSyncAdapter;
use App\Benchmark\Charts;
use App\Benchmark\Fixtures;
use App\Benchmark\MongoCommandCounter;
use App\Benchmark\Report;
use App\Benchmark\Runner;
use App\Benchmark\RunEnvironment;
use App\Benchmark\Summary;
use App\Benchmark\Targets;
use App\Services\ArticleWriter;
use App\Support\BlogImages;
use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Throwable;

class BlogBenchmark extends Command
{
    protected $signature = 'blog:benchmark
        {--profile=smoke : ci, smoke, medium, large or full (config/benchmark.php)}
        {--seed=42 : seed of the generated data, workload and order}
        {--repeat= : repetitions of every scale (default: the profile\'s)}
        {--output= : JSON report path; the CSV, markdown summary and SVG chart are written next to it}
        {--durability= : default (the client sets no write concern) or journaled (MongoDB writes wait for the journal); default: BENCH_MONGO_JOURNAL}
        {--link-order=strict : strict, or unordered to accept (and count) links whose order an implementation changed}';

    protected $description = 'Compare MySQL, MongoDB without copies, laravel-mongo-auto-sync (synchronous and queued) and hand-written MongoDB sync on the blog operations';

    public const ADAPTERS = ['mysql', 'mongodb_referenced', 'mongodb_autosync', 'mongodb_autosync_queue', 'mongodb_manual'];

    public function handle(ArticleWriter $writer): int
    {
        $profileName = (string) $this->option('profile');
        $profile = config("benchmark.profiles.$profileName");
        if (! is_array($profile)) {
            $this->error("Unknown profile \"$profileName\": use ".implode(', ', array_keys(config('benchmark.profiles'))).'.');

            return self::INVALID;
        }
        if (! ctype_digit((string) $this->option('seed'))) {
            $this->error('--seed must be a non-negative integer.');

            return self::INVALID;
        }
        $repeat = $this->option('repeat') ?? (string) $profile['repeat'];
        if (! ctype_digit((string) $repeat) || (int) $repeat < 1) {
            $this->error('--repeat must be a positive integer.');

            return self::INVALID;
        }
        $durability = $this->option('durability') ?? (config('benchmark.mongodb.journal') ? 'journaled' : 'default');
        if (! in_array($durability, ['default', 'journaled'], true)) {
            $this->error('--durability must be default or journaled.');

            return self::INVALID;
        }
        config(['benchmark.mongodb.journal' => $durability === 'journaled']);
        $linkOrder = (string) $this->option('link-order');
        if (! in_array($linkOrder, ['strict', 'unordered'], true)) {
            $this->error('--link-order must be strict or unordered.');

            return self::INVALID;
        }
        $seed = (int) $this->option('seed');
        $repeat = (int) $repeat;
        $output = $this->option('output') ?: storage_path("benchmarks/blog-benchmark-$profileName.json");

        // validate every target before connecting to anything
        $demoDatabase = (string) config('database.connections.mongodb.database');
        try {
            $targets = Targets::validated(
                [
                    'autosync' => (string) config('benchmark.mongodb.autosync_database'),
                    'queue' => (string) config('benchmark.mongodb.queue_database'),
                    'manual' => (string) config('benchmark.mongodb.manual_database'),
                    'plain' => (string) config('benchmark.mongodb.plain_database'),
                ],
                (string) config('benchmark.mysql.database'),
                array_values(array_unique([$demoDatabase, 'blog', 'blog_testing'])),
            );
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        ini_set('memory_limit', (string) config('benchmark.memory_limit'));
        $host = (string) config('benchmark.mongodb.host');
        $port = (int) config('benchmark.mongodb.port');
        config([
            'database.connections.benchmark_mongodb_manual.host' => $host,
            'database.connections.benchmark_mongodb_manual.port' => $port,
            'database.connections.benchmark_mongodb_manual.database' => $targets->mongodb('manual'),
            'database.connections.benchmark_mongodb_plain.host' => $host,
            'database.connections.benchmark_mongodb_plain.port' => $port,
            'database.connections.benchmark_mongodb_plain.database' => $targets->mongodb('plain'),
            'database.connections.benchmark_mysql.database' => $targets->mysqlDatabase,
            'database.connections.benchmark_mongodb_manual.options' => self::journal(),
            'database.connections.benchmark_mongodb_plain.options' => self::journal(),
            'database.connections.mongodb.options' => self::journal((array) config('database.connections.mongodb.options')),
        ]);
        DB::purge('benchmark_mongodb_manual');
        DB::purge('benchmark_mongodb_plain');
        DB::purge('benchmark_mysql');
        AutoSyncAdapter::forgetActiveConnection();

        $worker = null;
        $started = microtime(true);
        try {
            Targets::assertConnected($targets->mongodb('manual'), DB::connection('benchmark_mongodb_manual')->getDatabaseName());
            Targets::assertConnected($targets->mongodb('plain'), DB::connection('benchmark_mongodb_plain')->getDatabaseName());
            Targets::assertConnected($targets->mysqlDatabase, DB::connection('benchmark_mysql')->getDatabaseName());

            MongoCommandCounter::instance();
            DB::connection('benchmark_mysql')->disableQueryLog();

            $worker = new Process(
                [PHP_BINARY, base_path('artisan'), 'blog:benchmark-worker', $targets->mongodb('queue'), '--sleep='.config('benchmark.queue.worker_sleep'), ...(config('benchmark.mongodb.journal') ? ['--journal'] : [])],
                base_path(),
            );
            $worker->setTimeout(null);
            $worker->start();

            $adapters = [
                new MySqlAdapter($targets->mysqlDatabase),
                new PlainMongoAdapter('benchmark_mongodb_plain', $targets->mongodb('plain')),
                new AutoSyncAdapter($targets->mongodb('autosync'), $writer, $host, $port),
                new QueuedAutoSyncAdapter($targets->mongodb('queue'), $writer, $host, $port, fn () => $worker->isRunning(), (float) config('benchmark.queue.timeout')),
                new ManualMongoAdapter('benchmark_mongodb_manual', $targets->mongodb('manual')),
            ];
            $runner = new Runner($adapters, fn (string $line) => $this->line($line), $linkOrder === 'strict');

            $scales = [];
            foreach ($profile['scales'] as $scale) {
                $fixtures = new Fixtures(
                    $seed, $profile['articles'], $scale['categories'], $scale['links'],
                    $profile['warmup'], $profile['samples'], BlogImages::all(),
                    $profile['bulk_size'], $profile['batch_size'],
                );
                $runs = [];
                for ($r = 1; $r <= $repeat; $r++) {
                    $runs[] = $runner->run($fixtures, $r);
                }
                $scales[] = Summary::scale($fixtures, $runs, ['mongodb_autosync_queue']);
            }

            $environment = $this->environment($adapters, $profile, $repeat);
        } catch (Throwable $exception) {
            $this->error('Benchmark failed: '.$exception->getMessage());
            if ($worker?->isRunning() === false && trim($worker->getErrorOutput().$worker->getOutput()) !== '') {
                $this->line('Worker output: '.trim($worker->getErrorOutput().$worker->getOutput()));
            }

            return self::FAILURE;
        } finally {
            $worker?->stop(5);
        }

        $report = [
            'schema' => 2,
            'profile' => $profileName,
            'seed' => $seed,
            'generated_at' => now('UTC')->toIso8601String(),
            'duration_s' => round(microtime(true) - $started, 1),
            'status' => 'passed',
            'errors' => 0,
            'timeouts' => 0,
            'command' => sprintf('php artisan blog:benchmark --profile=%s --seed=%d --repeat=%d --durability=%s', $profileName, $seed, $repeat, $durability).($linkOrder === 'strict' ? '' : ' --link-order=unordered'),
            'link_order' => $linkOrder,
            'durability' => $durability,
            'environment' => $environment['environment'],
            'adapters' => $environment['adapters'],
            'scales' => $scales,
        ];

        if (! is_dir(dirname($output))) {
            mkdir(dirname($output), 0755, true);
        }
        $base = preg_replace('/\.json$/', '', $output);
        file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n");
        file_put_contents("$base.csv", Report::csv($report));
        file_put_contents("$base.md", Report::markdown($report, basename($output)));
        file_put_contents("$base.svg", Charts::latency($report));

        $this->info("Benchmark passed in {$report['duration_s']} s.");
        $this->line("JSON: $output");
        $this->line("CSV: $base.csv");
        $this->line("Summary: $base.md");
        $this->line("Chart: $base.svg");

        return self::SUCCESS;
    }

    /**
     * @param  list<\App\Benchmark\Adapters\Adapter>  $adapters
     * @param  array<string, mixed>  $profile
     * @return array{environment: array<string, mixed>, adapters: array<string, mixed>}
     */
    private function environment(array $adapters, array $profile, int $repeat): array
    {
        $packages = [];
        foreach (['laravel/framework', 'mongodb/laravel-mongodb', 'mongodb/mongodb', 'offline-agency/laravel-mongo-auto-sync'] as $package) {
            $packages[$package] = [
                'version' => InstalledVersions::getPrettyVersion($package),
                'reference' => InstalledVersions::getReference($package),
            ];
        }

        $git = fn (string $args) => trim((string) @shell_exec('git -C '.escapeshellarg(base_path()).' '.$args.' 2>/dev/null'));
        $described = [];
        foreach ($adapters as $adapter) {
            $described[$adapter->name()] = ['description' => $adapter->description()] + $adapter->environment();
        }

        return [
            'environment' => [
                'php' => PHP_VERSION,
                'ext_mongodb' => phpversion('mongodb'),
                'opcache' => function_exists('opcache_get_status') && (opcache_get_status(false)['opcache_enabled'] ?? false),
                'xdebug' => extension_loaded('xdebug') ? ini_get('xdebug.mode') : 'not loaded',
                'memory_limit' => ini_get('memory_limit'),
                'packages' => $packages,
                'blog_commit' => RunEnvironment::commit($git, (string) config('benchmark.blog_commit')),
                'hardware' => RunEnvironment::hardware(
                    PHP_OS_FAMILY,
                    fn (string $command) => trim((string) @shell_exec($command.' 2>/dev/null')),
                    fn (string $path) => (string) @file_get_contents($path),
                ),
                'host' => RunEnvironment::host(config('benchmark.host_description')),
                'parameters' => [
                    'articles' => $profile['articles'],
                    'scales' => $profile['scales'],
                    'warmup' => $profile['warmup'],
                    'samples' => $profile['samples'],
                    'bulk_size' => $profile['bulk_size'],
                    'batch_size' => $profile['batch_size'],
                    'repeat' => $repeat,
                    'worker_sleep_s' => (float) config('benchmark.queue.worker_sleep'),
                    'queue_timeout_s' => (float) config('benchmark.queue.timeout'),
                ],
            ],
            'adapters' => $described,
        ];
    }

    /**
     * The URI options of a benchmark MongoDB connection: journal=true when the run waits for the journal.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public static function journal(array $options = []): array
    {
        unset($options['journal']);

        return config('benchmark.mongodb.journal') ? $options + ['journal' => true] : $options;
    }
}
