<?php

namespace App\Benchmark;

use App\Benchmark\Adapters\Adapter;
use App\Services\ArticleWriter;
use Closure;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Runs every operation of one scale on every adapter, once (one repetition).
 *
 * - The operations run in an order shuffled from the seed and the repetition number.
 * - Sample i runs on every adapter before sample i + 1, in an adapter order shuffled per sample,
 *   so drift (cache warm-up, background flushes) spreads evenly.
 * - Only the operation call is timed (hrtime). Work an adapter leaves to a queue is waited for
 *   after the timed interval (settle) and reported separately.
 * - After each sample, read results must be identical across adapters, and every adapter must
 *   hold the expected state of what the write touched, in both directions of the link. Any
 *   difference throws, and the command fails without a report.
 */
final class Runner
{
    public const OPERATIONS = [
        'read_article_detail',
        'read_article_by_id',
        'read_category_page',
        'read_filtered_page',
        'read_article_list',
        'read_category_detail',
        'create_article',
        'import_articles',
        'rename_article',
        'reassign_article',
        'bulk_update_articles',
        'rename_category',
        'delete_article',
        'bulk_delete_articles',
    ];

    public const READS = ['read_article_detail', 'read_article_by_id', 'read_category_page', 'read_filtered_page', 'read_article_list', 'read_category_detail'];

    /** Untouched articles re-checked on every adapter at the end, besides every touched one. */
    private const FINAL_SAMPLE = 200;

    /** @var array<int, array{exists: bool, title: string|null, slug: string|null, publication_date: string|null, categories: list<string>, copies: array<string, string>}> */
    private array $expected = [];

    /** @var array<string, string> category slug => expected name */
    private array $categoryNames = [];

    /** @var array<int, true> */
    private array $touched = [];

    private int $nextNumber = 0;

    /** @var array<string, int> adapter => reads and states that matched only once the order of the links was ignored */
    private array $orderOnly = [];

    /**
     * @param  list<Adapter>  $adapters
     * @param  Closure(string): void|null  $progress
     */
    public function __construct(
        private readonly array $adapters,
        private readonly ?Closure $progress = null,
        private readonly bool $strictLinkOrder = true,
    ) {}

    /**
     * @return array{operation_order: list<string>, operations: array<string, array<string, array<string, list<mixed>>>>, plans: array<string, array<string, array<string, mixed>>>, storage: array<string, array{data_bytes: int, index_bytes: int}>}
     */
    public function run(Fixtures $fixtures, int $repetition = 1): array
    {
        $random = new Randomizer(new Mt19937($fixtures->seed * 7919 + $repetition));
        $this->say("scale {$fixtures->name()}, repetition $repetition: seeding {$fixtures->articleCount} articles, {$fixtures->categoryCount} categories, {$fixtures->links} link(s) per article");
        foreach ($this->adapters as $adapter) {
            $adapter->setUp($fixtures);
        }
        $this->expected = $this->touched = [];
        $this->orderOnly = array_fill_keys(array_map(fn (Adapter $a) => $a->name(), $this->adapters), 0);
        foreach ($fixtures->articles as $article) {
            $this->expected[$article['id']] = self::linked($article['title'], $article['slug'], $article['publication_date'], $article['categories']);
        }
        $this->categoryNames = array_column($fixtures->categories, 'name', 'slug');
        $this->nextNumber = $fixtures->articleCount + 1;
        $this->assertIntegrity('after seeding');

        $plans = [];
        foreach (self::READS as $operation) {
            foreach ($this->adapters as $adapter) {
                $adapter->activate();
                $plan = $adapter->explain($operation, $fixtures->workload[$operation][0]);
                if ($plan['full_scan']) {
                    throw new RuntimeException("$operation on {$adapter->name()} scans the whole collection or table: ".json_encode($plan));
                }
                $plans[$operation][$adapter->name()] = $plan;
            }
        }

        $articles = array_column($fixtures->articles, null, 'id');
        $order = $random->shuffleArray(self::OPERATIONS);
        $operations = [];
        foreach ($order as $operation) {
            $this->say("  $operation");
            $results = array_fill_keys(array_map(fn (Adapter $a) => $a->name(), $this->adapters), [
                'latency_ms' => [], 'commands' => [], 'memory_bytes' => [], 'consistency_ms' => [], 'job_ms' => [], 'jobs' => [],
            ]);
            foreach ($fixtures->workload[$operation] as $i => $input) {
                $outputs = [];
                foreach ($random->shuffleArray($this->adapters) as $adapter) {
                    $adapter->activate();
                    $prepared = $operation === 'reassign_article' ? $adapter->prepareReassign($input, $this->current($articles, $input['id'])) : null;

                    memory_reset_peak_usage();
                    $memory = memory_get_usage();
                    $adapter->startCounting();
                    $startedAt = microtime(true);
                    $start = hrtime(true);
                    $output = $this->call($adapter, $operation, $input, $prepared);
                    $elapsed = (hrtime(true) - $start) / 1e6;
                    $count = $adapter->takeCounts();
                    $peak = memory_get_peak_usage() - $memory;
                    $settled = $adapter->settle($startedAt);

                    if ($i >= $fixtures->warmup) {
                        $r = &$results[$adapter->name()];
                        $r['latency_ms'][] = $elapsed;
                        $r['commands'][] = $count;
                        $r['memory_bytes'][] = $peak;
                        $r['consistency_ms'][] = $settled['consistent_ms'] ?? $elapsed;
                        $r['job_ms'][] = $settled['job_ms'] ?? 0.0;
                        $r['jobs'][] = $settled['jobs'] ?? 0;
                        unset($r);
                    }
                    $outputs[$adapter->name()] = $output;
                }
                $this->verify($operation, $input, $outputs, $i);
            }
            $operations[$operation] = $results;
        }

        $this->assertIntegrity('after the run');
        $this->assertFinalStates($random);

        $storage = [];
        foreach ($this->adapters as $adapter) {
            $adapter->activate();
            $storage[$adapter->name()] = $adapter->storage();
        }

        return [
            'operation_order' => $order, 'operations' => $operations, 'plans' => $plans, 'storage' => $storage,
            'link_order' => ['policy' => $this->strictLinkOrder ? 'strict' : 'unordered', 'order_only_differences' => $this->orderOnly],
        ];
    }

    /**
     * The article as the edit form shows it: the seeded fields with the current title and links.
     *
     * @param  array<int, array<string, mixed>>  $articles
     * @return array<string, mixed>
     */
    private function current(array $articles, int $id): array
    {
        return ['title' => $this->expected[$id]['title'], 'categories' => $this->expected[$id]['categories'], 'publication_date' => $this->expected[$id]['publication_date']] + $articles[$id];
    }

    private function call(Adapter $adapter, string $operation, mixed $input, mixed $prepared): mixed
    {
        return match ($operation) {
            'read_article_detail' => $adapter->readArticleDetail($input),
            'read_article_by_id' => $adapter->readArticleById($input),
            'read_category_page' => $adapter->readCategoryPage($input),
            'read_filtered_page' => $adapter->readFilteredPage($input),
            'read_article_list' => $adapter->readArticleList($input),
            'read_category_detail' => $adapter->readCategoryDetail($input),
            'create_article' => $adapter->createArticle($input),
            'import_articles' => $adapter->importArticles($input),
            'rename_article' => $adapter->renameArticle($input),
            'reassign_article' => $adapter->reassignArticle($input, $prepared),
            'bulk_update_articles' => $adapter->bulkUpdateArticles($input),
            'rename_category' => $adapter->renameCategory($input),
            'delete_article' => $adapter->deleteArticle($input),
            'bulk_delete_articles' => $adapter->bulkDeleteArticles($input),
        };
    }

    /**
     * @param  array<string, mixed>  $outputs
     */
    private function verify(string $operation, mixed $input, array $outputs, int $i): void
    {
        if (in_array($operation, self::READS, true)) {
            // the first implementation of the list is the reference, whatever order the samples ran in
            $reference = $outputs[$this->adapters[0]->name()];
            $empty = $reference === null || (in_array($operation, ['read_category_page', 'read_article_list', 'read_category_detail'], true) && $reference['articles'] === []);
            if ($empty) {
                throw new RuntimeException("$operation #$i returned nothing for ".json_encode($input));
            }
            foreach ($outputs as $name => $output) {
                if (! $this->matches($name, $output, $reference)) {
                    throw new RuntimeException(sprintf(
                        "%s #%d: %s differs from %s\n%s\n%s",
                        $operation, $i, $name, $this->adapters[0]->name(),
                        json_encode($output), json_encode($reference),
                    ));
                }
            }

            return;
        }

        $context = "$operation #$i";
        switch ($operation) {
            case 'create_article':
                $id = $this->nextNumber++;
                $this->expected[$id] = self::linked($input['title'], ArticleWriter::slug($input['title'], $id), $input['publication_date'], $input['categories']);
                $this->assertState($id, $context);
                break;
            case 'import_articles':
                foreach ($input as $article) {
                    $id = $this->nextNumber++;
                    $this->expected[$id] = self::linked($article['title'], $article['slug'], $article['publication_date'], $article['categories']);
                    $this->assertState($id, $context);
                }
                break;
            case 'rename_article':
                $e = $this->expected[$input['id']];
                $this->expected[$input['id']] = self::linked($input['title'], $input['slug'], $e['publication_date'], $e['categories']);
                $this->assertState($input['id'], $context);
                break;
            case 'reassign_article':
                $e = $this->expected[$input['id']];
                $this->expected[$input['id']] = self::linked($e['title'], $e['slug'], $e['publication_date'], array_map(
                    fn (string $slug) => $slug === $input['from'] ? $input['to'] : $slug,
                    $e['categories'],
                ));
                $this->assertState($input['id'], $context);
                break;
            case 'bulk_update_articles':
                foreach ($input['ids'] as $id) {
                    $e = $this->expected[$id];
                    $this->expected[$id] = self::linked($e['title'], $e['slug'], $input['publication_date'], $e['categories']);
                    $this->assertState($id, $context);
                }
                break;
            case 'rename_category':
                $this->categoryNames[$input['slug']] = $input['name'];
                $this->assertCategory($input['slug'], $context);
                break;
            case 'delete_article':
            case 'bulk_delete_articles':
                foreach ($input['ids'] ?? [$input['id']] as $id) {
                    $this->expected[$id] = ['exists' => false, 'title' => null, 'slug' => null, 'publication_date' => null, 'categories' => [], 'copies' => []];
                    $this->assertState($id, $context);
                }
                break;
        }
    }

    /**
     * @param  list<string>  $categories
     * @return array{exists: bool, title: string|null, slug: string|null, publication_date: string|null, categories: list<string>, copies: array<string, string>}
     */
    private static function linked(string $title, string $slug, string $publicationDate, array $categories): array
    {
        $copies = array_fill_keys($categories, $title);
        ksort($copies);

        return ['exists' => true, 'title' => $title, 'slug' => $slug, 'publication_date' => $publicationDate, 'categories' => $categories, 'copies' => $copies];
    }

    private function assertState(int $id, string $context): void
    {
        $this->touched[$id] = true;
        foreach ($this->adapters as $adapter) {
            $adapter->activate();
            $state = $adapter->state($id);
            if (! $this->matches($adapter->name(), $state, $this->expected[$id])) {
                throw new RuntimeException(sprintf(
                    "%s: article %d in %s is not in the expected state\nstored:   %s\nexpected: %s",
                    $context, $id, $adapter->name(), json_encode($state), json_encode($this->expected[$id]),
                ));
            }
        }
    }

    /**
     * Whether a read or a stored state equals the expected one. With the unordered policy, a value that differs
     * only in the order of an article's categories still matches, and is counted for the adapter: the report
     * shows how often an implementation lost the order of the links.
     */
    private function matches(string $adapter, mixed $actual, mixed $expected): bool
    {
        if ($actual === $expected) {
            return true;
        }
        if ($this->strictLinkOrder || self::withoutLinkOrder($actual) !== self::withoutLinkOrder($expected)) {
            return false;
        }
        $this->orderOnly[$adapter]++;

        return true;
    }

    /**
     * The value with every list under a "categories" key sorted.
     */
    private static function withoutLinkOrder(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::withoutLinkOrder($item);
            if ($key === 'categories' && is_array($value[$key]) && array_is_list($value[$key])) {
                usort($value[$key], fn (mixed $a, mixed $b) => strcmp((string) json_encode($a), (string) json_encode($b)));
            }
        }

        return $value;
    }

    private function assertCategory(string $slug, string $context): void
    {
        $expected = ['name' => $this->categoryNames[$slug], 'stale_copies' => 0];
        foreach ($this->adapters as $adapter) {
            $adapter->activate();
            $state = $adapter->categoryState($slug);
            if ($state !== $expected) {
                throw new RuntimeException(sprintf('%s: category %s in %s is %s, expected %s', $context, $slug, $adapter->name(), json_encode($state), json_encode($expected)));
            }
        }
    }

    /**
     * Every article a write touched, and a seeded sample of the others, on every adapter.
     */
    private function assertFinalStates(Randomizer $random): void
    {
        $this->say('  checking the touched articles and a sample of the others on every adapter');
        $untouched = array_values(array_diff(array_keys($this->expected), array_keys($this->touched)));
        $sample = array_slice($random->shuffleArray($untouched), 0, self::FINAL_SAMPLE);
        foreach ([...array_keys($this->touched), ...$sample] as $id) {
            $this->assertState($id, 'final state');
        }
        foreach (array_keys($this->categoryNames) as $slug) {
            $this->assertCategory($slug, 'final state');
        }
    }

    private function assertIntegrity(string $when): void
    {
        foreach ($this->adapters as $adapter) {
            $adapter->activate();
            $problems = $adapter->integrity();
            if ($problems !== []) {
                throw new RuntimeException(sprintf(
                    "%s: %s is inconsistent (%d problems):\n%s",
                    $when, $adapter->name(), count($problems), implode("\n", array_slice($problems, 0, 10)),
                ));
            }
        }
    }

    private function say(string $line): void
    {
        if ($this->progress !== null) {
            ($this->progress)($line);
        }
    }
}
