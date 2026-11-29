<?php

namespace App\Benchmark;

use App\Benchmark\Adapters\Adapter;
use Closure;
use RuntimeException;

/**
 * Runs the six operations of one scale on every adapter.
 *
 * Samples are interleaved: sample i runs on every adapter before sample i + 1, starting from a
 * different adapter each time, so drift (cache warm-up, background flushes) spreads evenly.
 * Only the operation call is inside the timed interval. Equality of the results, the expected
 * stored state and the integrity of both projections are checked outside it; any difference
 * throws, and the command fails.
 */
final class Runner
{
    public const OPERATIONS = [
        'read_article_detail',
        'read_category_page',
        'create_article',
        'rename_article',
        'reassign_article',
        'delete_article',
    ];

    /** @var array<int, array{exists: bool, title: string|null, slug: string|null, categories: list<string>, copies: array<string, string>}> */
    private array $expected = [];

    /**
     * @param  list<Adapter>  $adapters
     * @param  Closure(string): void|null  $progress
     */
    public function __construct(private readonly array $adapters, private readonly ?Closure $progress = null) {}

    /**
     * @return array<string, mixed> the scale's report entry
     */
    public function run(Fixtures $fixtures): array
    {
        $this->say("scale {$fixtures->name()}: seeding {$fixtures->articleCount} articles, {$fixtures->categoryCount} categories, {$fixtures->links} link(s) per article");
        foreach ($this->adapters as $adapter) {
            $adapter->setUp($fixtures);
        }
        $this->expected = [];
        foreach ($fixtures->articles as $article) {
            $this->expected[$article['id']] = self::linked($article['title'], $article['slug'], $article['categories']);
        }
        $this->assertIntegrity('after seeding');

        $articles = array_column($fixtures->articles, null, 'id');
        $operations = [];
        foreach (self::OPERATIONS as $operation) {
            $this->say("  $operation");
            $timings = $counts = [];
            foreach ($fixtures->workload[$operation] as $i => $input) {
                $results = [];
                foreach ($this->rotated($i) as $adapter) {
                    $prepared = $operation === 'reassign_article' ? $adapter->prepareReassign($input, $articles[$input['id']]) : null;

                    $adapter->startCounting();
                    $start = hrtime(true);
                    $result = $this->call($adapter, $operation, $input, $prepared);
                    $elapsed = (hrtime(true) - $start) / 1e6;
                    $count = $adapter->takeCounts();

                    if ($i >= $fixtures->warmup) {
                        $timings[$adapter->name()][] = $elapsed;
                        $counts[$adapter->name()][] = $count;
                    }
                    $results[$adapter->name()] = $result;
                }
                $this->verify($operation, $input, $results, $fixtures, $i);
            }

            foreach ($this->adapters as $adapter) {
                $name = $adapter->name();
                $operations[$operation][$name] = Stats::latency($timings[$name]) + [
                    'db_commands' => self::commandSummary($counts[$name]),
                ];
            }
        }

        $this->assertIntegrity('after the run');
        $this->assertAllStates();

        return [
            'name' => $fixtures->name(),
            'articles' => $fixtures->articleCount,
            'categories' => $fixtures->categoryCount,
            'links_per_article' => $fixtures->links,
            'articles_per_category' => round($fixtures->articleCount * $fixtures->links / $fixtures->categoryCount, 1),
            'warmup' => $fixtures->warmup,
            'samples' => $fixtures->samples,
            'operations' => $operations,
        ];
    }

    private function call(Adapter $adapter, string $operation, mixed $input, mixed $prepared): mixed
    {
        return match ($operation) {
            'read_article_detail' => $adapter->readArticleDetail($input),
            'read_category_page' => $adapter->readCategoryPage($input),
            'create_article' => $adapter->createArticle($input),
            'rename_article' => $adapter->renameArticle($input),
            'reassign_article' => $adapter->reassignArticle($input, $prepared),
            'delete_article' => $adapter->deleteArticle($input),
        };
    }

    /**
     * @param  array<string, mixed>  $results
     */
    private function verify(string $operation, mixed $input, array $results, Fixtures $fixtures, int $i): void
    {
        if (str_starts_with($operation, 'read_')) {
            $reference = reset($results);
            if ($reference === null || ($operation === 'read_category_page' && $reference['articles'] === [])) {
                throw new RuntimeException("$operation #$i returned nothing for ".json_encode($input));
            }
            foreach ($results as $name => $result) {
                if ($result !== $reference) {
                    throw new RuntimeException(sprintf(
                        "%s #%d: %s differs from %s\n%s\n%s",
                        $operation, $i, $name, array_key_first($results),
                        json_encode($result), json_encode($reference),
                    ));
                }
            }

            return;
        }

        $id = match ($operation) {
            'create_article' => $fixtures->articleCount + $i + 1,
            default => $input['id'],
        };
        $this->expected[$id] = match ($operation) {
            'create_article' => self::linked($input['title'], $input['slug'], $input['categories']),
            'rename_article' => self::linked($input['title'], $input['slug'], $this->expected[$id]['categories']),
            'reassign_article' => self::linked(
                $this->expected[$id]['title'],
                $this->expected[$id]['slug'],
                array_map(fn (string $slug) => $slug === $input['from'] ? $input['to'] : $slug, $this->expected[$id]['categories']),
            ),
            'delete_article' => ['exists' => false, 'title' => null, 'slug' => null, 'categories' => [], 'copies' => []],
        };
        $this->assertState($id, "$operation #$i");
    }

    /**
     * @param  list<string>  $categories
     * @return array{exists: bool, title: string|null, slug: string|null, categories: list<string>, copies: array<string, string>}
     */
    private static function linked(string $title, string $slug, array $categories): array
    {
        $copies = array_fill_keys($categories, $title);
        ksort($copies);

        return ['exists' => true, 'title' => $title, 'slug' => $slug, 'categories' => $categories, 'copies' => $copies];
    }

    private function assertState(int $id, string $context): void
    {
        foreach ($this->adapters as $adapter) {
            $state = $adapter->state($id);
            if ($state !== $this->expected[$id]) {
                throw new RuntimeException(sprintf(
                    "%s: article %d in %s is not in the expected state\nstored:   %s\nexpected: %s",
                    $context, $id, $adapter->name(), json_encode($state), json_encode($this->expected[$id]),
                ));
            }
        }
    }

    private function assertAllStates(): void
    {
        $this->say('  checking every article on every adapter');
        foreach (array_keys($this->expected) as $id) {
            $this->assertState($id, 'final state');
        }
    }

    private function assertIntegrity(string $when): void
    {
        foreach ($this->adapters as $adapter) {
            $problems = $adapter->integrity();
            if ($problems !== []) {
                throw new RuntimeException(sprintf(
                    "%s: %s is inconsistent (%d problems):\n%s",
                    $when, $adapter->name(), count($problems), implode("\n", array_slice($problems, 0, 10)),
                ));
            }
        }
    }

    /**
     * @return list<Adapter>
     */
    private function rotated(int $i): array
    {
        $shift = $i % count($this->adapters);

        return [...array_slice($this->adapters, $shift), ...array_slice($this->adapters, 0, $shift)];
    }

    /**
     * @param  list<array{total: int, by_command: array<string, int>}>  $counts
     * @return array{per_call_p50: float, per_call_max: int, by_command_per_call: array<string, float>}
     */
    private static function commandSummary(array $counts): array
    {
        $byCommand = [];
        foreach ($counts as $count) {
            foreach ($count['by_command'] as $command => $n) {
                $byCommand[$command] = ($byCommand[$command] ?? 0) + $n;
            }
        }
        ksort($byCommand);

        return [
            'per_call_p50' => Stats::median(array_column($counts, 'total')),
            'per_call_max' => max(array_column($counts, 'total')),
            'by_command_per_call' => array_map(fn (int $n) => round($n / count($counts), 2), $byCommand),
        ];
    }

    private function say(string $line): void
    {
        if ($this->progress !== null) {
            ($this->progress)($line);
        }
    }
}
