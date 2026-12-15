<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Fixtures;
use App\Benchmark\Runner;
use App\Benchmark\Summary;

/**
 * A complete schema-2 report built from in-memory implementations named like the real ones,
 * for the renderers (CSV, markdown, SVG): every number comes from a real Runner and Summary pass.
 */
final class SampleReport
{
    public const ADAPTERS = ['mysql', 'mongodb_referenced', 'mongodb_autosync', 'mongodb_autosync_queue', 'mongodb_manual'];

    /**
     * @param  list<string>  $adapters
     * @param  list<array{categories: int, links: int}>  $scales
     * @return array<string, mixed>
     */
    public static function build(array $adapters = self::ADAPTERS, array $scales = [['categories' => 6, 'links' => 2]], int $repeat = 2, bool $strict = true): array
    {
        $implementations = array_map(
            fn (string $name) => new InMemoryAdapter($name, $name === 'mongodb_referenced' && ! $strict ? 'link-order' : null, $name === 'mongodb_autosync_queue'),
            $adapters,
        );
        $runner = new Runner($implementations, null, $strict);
        $summaries = [];
        foreach ($scales as $scale) {
            $fixtures = new Fixtures(42, 60, $scale['categories'], $scale['links'], 1, 5, ['a.jpg'], 2, 3);
            $runs = [];
            for ($r = 1; $r <= $repeat; $r++) {
                $runs[] = $runner->run($fixtures, $r);
            }
            $summaries[] = Summary::scale($fixtures, $runs, ['mongodb_autosync_queue']);
        }

        $described = [];
        foreach ($adapters as $name) {
            $described[$name] = ['description' => "the $name implementation", 'server' => str_starts_with($name, 'mysql') ? 'MySQL 8.4.13' : 'MongoDB 8.0.40'];
        }

        return [
            'schema' => 2,
            'profile' => 'ci',
            'seed' => 42,
            'generated_at' => '2026-12-12T10:00:00+00:00',
            'duration_s' => 1.5,
            'status' => 'passed',
            'errors' => 0,
            'timeouts' => 0,
            'command' => 'php artisan blog:benchmark --profile=ci --seed=42 --repeat=2 --durability=default',
            'link_order' => $strict ? 'strict' : 'unordered',
            'durability' => 'default',
            'environment' => [
                'php' => '8.5.13',
                'ext_mongodb' => '2.5.10',
                'opcache' => false,
                'xdebug' => 'not loaded',
                'memory_limit' => '4G',
                'packages' => [
                    'offline-agency/laravel-mongo-auto-sync' => ['version' => 'v4.1.0', 'reference' => 'abcdef0123456789'],
                    'local/package' => ['version' => 'dev-main', 'reference' => null],
                ],
                'blog_commit' => 'abc123',
                'hardware' => ['os' => 'Linux', 'cpu' => 'aarch64', 'cores' => 12, 'memory_gb' => 11.7],
                'host' => 'Apple M4 Pro, 14 cores, 24 GB',
                'parameters' => [
                    'articles' => 60, 'scales' => $scales, 'warmup' => 1, 'samples' => 5, 'bulk_size' => 2, 'batch_size' => 3,
                    'repeat' => $repeat, 'worker_sleep_s' => 0.01, 'queue_timeout_s' => 60.0,
                ],
            ],
            'adapters' => $described,
            'scales' => $summaries,
        ];
    }
}
