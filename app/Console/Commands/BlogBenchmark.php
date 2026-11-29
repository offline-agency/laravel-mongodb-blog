<?php

namespace App\Console\Commands;

use App\Benchmark\Adapters\AutoSyncAdapter;
use App\Benchmark\Adapters\ManualMongoAdapter;
use App\Benchmark\Adapters\MySqlAdapter;
use App\Benchmark\Fixtures;
use App\Benchmark\MongoCommandCounter;
use App\Benchmark\Report;
use App\Benchmark\Runner;
use App\Benchmark\Targets;
use App\Services\ArticleWriter;
use App\Support\BlogImages;
use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class BlogBenchmark extends Command
{
    protected $signature = 'blog:benchmark
        {--profile=smoke : smoke or full (config/benchmark.php)}
        {--seed=42 : seed of the generated data and workload}
        {--output= : JSON report path; the markdown summary is written next to it}';

    protected $description = 'Compare laravel-mongo-auto-sync, hand-written MongoDB sync and MySQL on the blog operations';

    public function handle(ArticleWriter $writer): int
    {
        $profileName = (string) $this->option('profile');
        $profile = config("benchmark.profiles.$profileName");
        if (! is_array($profile)) {
            $this->error("Unknown profile \"$profileName\": use ".implode(' or ', array_keys(config('benchmark.profiles'))).'.');

            return self::INVALID;
        }
        if (! ctype_digit((string) $this->option('seed'))) {
            $this->error('--seed must be a non-negative integer.');

            return self::INVALID;
        }
        $seed = (int) $this->option('seed');
        $output = $this->option('output') ?: storage_path("benchmarks/blog-benchmark-$profileName.json");

        // validate every target before connecting to anything
        $demoDatabase = (string) config('database.connections.mongodb.database');
        try {
            $targets = Targets::validated(
                (string) config('benchmark.mongodb.autosync_database'),
                (string) config('benchmark.mongodb.manual_database'),
                (string) config('benchmark.mysql.database'),
                array_values(array_unique([$demoDatabase, 'blog', 'blog_testing'])),
            );
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        // the blog's own "mongodb" connection now points at the AutoSync benchmark database
        $host = config('benchmark.mongodb.host');
        $port = config('benchmark.mongodb.port');
        config([
            'database.connections.mongodb.host' => $host,
            'database.connections.mongodb.port' => $port,
            'database.connections.mongodb.dsn' => null,
            'database.connections.mongodb.database' => $targets->autosyncDatabase,
            'database.connections.benchmark_mongodb_manual.host' => $host,
            'database.connections.benchmark_mongodb_manual.port' => $port,
            'database.connections.benchmark_mongodb_manual.database' => $targets->manualDatabase,
            'database.connections.benchmark_mysql.database' => $targets->mysqlDatabase,
            // measure the synchronous path: target writes inside the request
            'laravel-mongo-auto-sync.use_background_sync' => false,
        ]);
        DB::purge('mongodb');
        DB::purge('benchmark_mongodb_manual');
        DB::purge('benchmark_mysql');
        Targets::assertConnected($targets->autosyncDatabase, DB::connection('mongodb')->getDatabaseName());
        Targets::assertConnected($targets->manualDatabase, DB::connection('benchmark_mongodb_manual')->getDatabaseName());
        Targets::assertConnected($targets->mysqlDatabase, DB::connection('benchmark_mysql')->getDatabaseName());

        MongoCommandCounter::instance();
        DB::connection('benchmark_mysql')->disableQueryLog();
        $adapters = [
            new AutoSyncAdapter($targets->autosyncDatabase, $writer),
            new ManualMongoAdapter('benchmark_mongodb_manual', $targets->manualDatabase),
            new MySqlAdapter($targets->mysqlDatabase),
        ];
        $runner = new Runner($adapters, fn (string $line) => $this->line($line));

        $started = microtime(true);
        $scales = [];
        try {
            foreach ($profile['scales'] as $scale) {
                $scales[] = $runner->run(new Fixtures(
                    $seed, $profile['articles'], $scale['categories'], $scale['links'],
                    $profile['warmup'], $profile['samples'], BlogImages::all(),
                ));
            }
        } catch (Throwable $exception) {
            $this->error('Benchmark failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $report = [
            'schema' => 1,
            'profile' => $profileName,
            'seed' => $seed,
            'generated_at' => now('UTC')->toIso8601String(),
            'duration_s' => round(microtime(true) - $started, 1),
            'status' => 'passed',
            'environment' => $this->environment(),
            'adapters' => [
                'mongodb_autosync' => ['description' => 'MongoDB, ArticleWriter with storeWithSync/updateWithSync/destroyWithSync'] + $adapters[0]->environment(),
                'mongodb_manual' => ['description' => 'MongoDB, the same documents synchronised with hand-written driver calls'] + $adapters[1]->environment(),
                'mysql' => ['description' => 'MySQL, normalised tables with an indexed article_category pivot'] + $adapters[2]->environment(),
            ],
            'scales' => $scales,
        ];

        if (! is_dir(dirname($output))) {
            mkdir(dirname($output), 0755, true);
        }
        file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n");
        $markdown = preg_replace('/\.json$/', '', $output).'.md';
        file_put_contents($markdown, Report::markdown($report));

        $this->info("Benchmark passed in {$report['duration_s']} s.");
        $this->line("JSON: $output");
        $this->line("Summary: $markdown");

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function environment(): array
    {
        $packages = [];
        foreach (['laravel/framework', 'mongodb/laravel-mongodb', 'mongodb/mongodb', 'offline-agency/laravel-mongo-auto-sync'] as $package) {
            $packages[$package] = [
                'version' => InstalledVersions::getPrettyVersion($package),
                'reference' => InstalledVersions::getReference($package),
            ];
        }

        $git = fn (string $args) => trim((string) @shell_exec('git -C '.escapeshellarg(base_path()).' '.$args.' 2>/dev/null'));
        $commit = $git('rev-parse HEAD') ?: 'unknown';
        if ($commit !== 'unknown' && $git('status --porcelain --untracked-files=no') !== '') {
            $commit .= ' (with uncommitted changes)';
        }

        return [
            'php' => PHP_VERSION,
            'ext_mongodb' => phpversion('mongodb'),
            'opcache' => function_exists('opcache_get_status') && (opcache_get_status(false)['opcache_enabled'] ?? false),
            'xdebug' => extension_loaded('xdebug') ? ini_get('xdebug.mode') : 'not loaded',
            'packages' => $packages,
            'blog_commit' => $commit,
            'hardware' => $this->hardware(),
        ];
    }

    /**
     * @return array{os: string, cpu: string, cores: int, memory_gb: float}
     */
    private function hardware(): array
    {
        $read = fn (string $command) => trim((string) @shell_exec($command.' 2>/dev/null'));

        if (PHP_OS_FAMILY === 'Darwin') {
            $cpu = $read('sysctl -n machdep.cpu.brand_string');
            $cores = (int) $read('sysctl -n hw.ncpu');
            $memory = (int) $read('sysctl -n hw.memsize');
            $os = 'macOS '.$read('sw_vers -productVersion').' '.php_uname('m');
        } else {
            preg_match('/^model name\s*:\s*(.+)$/m', (string) @file_get_contents('/proc/cpuinfo'), $match);
            $cpu = $match[1] ?? php_uname('m');
            $cores = (int) $read('nproc');
            preg_match('/^MemTotal:\s+(\d+) kB/m', (string) @file_get_contents('/proc/meminfo'), $mem);
            $memory = (int) ($mem[1] ?? 0) * 1024;
            $os = php_uname('s').' '.php_uname('r').' '.php_uname('m');
        }

        return ['os' => $os, 'cpu' => $cpu ?: 'unknown', 'cores' => $cores, 'memory_gb' => round($memory / 1024 ** 3, 1)];
    }
}
