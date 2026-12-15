<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Adapters\Adapter;
use App\Benchmark\Fixtures;
use App\Services\ArticleWriter;
use ArrayObject;

/**
 * A reference implementation of the blog for the runner tests, held in PHP arrays.
 *
 * $fault breaks one behaviour on purpose: the runner must then refuse to produce a report.
 * $asynchronous makes every write report a queued job from settle(), like the queued AutoSync adapter.
 * $log, shared between adapters, records every timed call ("operation:adapter").
 */
final class InMemoryAdapter implements Adapter
{
    /** @var array<int, array{id: int, title: string, slug: string, publication_date: string, categories: list<string>}> */
    private array $articles = [];

    /** @var array<string, array<int, string>> category slug => article id => copied title */
    private array $copies = [];

    /** @var array<string, string> category slug => name */
    private array $categories = [];

    /** @var array<string, string> category slug => description */
    private array $descriptions = [];

    /** @var array<string, int> category slug => articles holding an outdated copy of it */
    private array $staleCategories = [];

    private int $next = 0;

    private int $pendingJobs = 0;

    public int $activations = 0;

    public int $setUps = 0;

    /**
     * @param  ArrayObject<int, string>|null  $log
     */
    public function __construct(
        private readonly string $name,
        private readonly ?string $fault = null,
        private readonly bool $asynchronous = false,
        private readonly ?ArrayObject $log = null,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return "in-memory reference implementation $this->name";
    }

    public function setUp(Fixtures $fixtures): void
    {
        $this->setUps++;
        $this->articles = $this->copies = $this->categories = $this->descriptions = $this->staleCategories = [];
        foreach ($fixtures->categories as $category) {
            $this->copies[$category['slug']] = [];
            $this->categories[$category['slug']] = $category['name'];
            $this->descriptions[$category['slug']] = $category['description'];
            $this->staleCategories[$category['slug']] = 0;
        }
        foreach ($fixtures->articles as $article) {
            $this->store($article['id'], $article);
        }
        $this->next = $fixtures->articleCount;
        $this->pendingJobs = 0;
    }

    /**
     * @param  array<string, mixed>  $article
     */
    private function store(int $id, array $article): void
    {
        $this->articles[$id] = [
            'id' => $id,
            'title' => $article['title'],
            'slug' => $article['slug'],
            'publication_date' => $article['publication_date'],
            'categories' => $article['categories'],
        ];
        foreach ($article['categories'] as $slug) {
            $this->copies[$slug][$id] = $article['title'];
        }
    }

    public function activate(): void
    {
        $this->activations++;
    }

    public function startCounting(): void {}

    public function takeCounts(): array
    {
        return ['total' => 1, 'by_command' => ['op' => 1]];
    }

    private function timed(string $operation, bool $write = false): void
    {
        $this->log?->append("$operation:$this->name");
        if ($write) {
            $this->pendingJobs++;
        }
    }

    // ---- reads ---------------------------------------------------------------------------------

    public function readArticleDetail(string $slug): ?array
    {
        $this->timed('read_article_detail');
        if ($this->fault === 'missing') {
            return null;
        }
        foreach ($this->articles as $article) {
            if ($article['slug'] === $slug) {
                return $this->detail($article);
            }
        }

        return null;
    }

    public function readArticleById(int $id): ?array
    {
        $this->timed('read_article_by_id');

        return isset($this->articles[$id]) ? $this->detail($this->articles[$id]) : null;
    }

    /**
     * @param  array{id: int, title: string, slug: string, publication_date: string, categories: list<string>}  $article
     * @return array<string, mixed>
     */
    private function detail(array $article): array
    {
        return [
            'id' => $article['id'],
            'title' => $this->fault === 'read' ? 'other' : $article['title'],
            'slug' => $article['slug'],
            'publication_date' => $article['publication_date'],
            'categories' => array_map(fn (string $slug) => ['slug' => $slug, 'name' => $this->categories[$slug]], $article['categories']),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function newestFirst(array $ids): array
    {
        usort($ids, fn (int $a, int $b) => [$this->articles[$b]['publication_date'], $b] <=> [$this->articles[$a]['publication_date'], $a]);

        return $ids;
    }

    public function readCategoryPage(string $slug): array
    {
        $this->timed('read_category_page');
        $ids = $this->newestFirst(array_keys($this->copies[$slug] ?? []));

        return [
            'category' => $this->categories[$slug] ?? null,
            'articles' => array_map(fn (int $id) => [
                'id' => $id,
                'title' => $this->articles[$id]['title'],
                'categories' => $this->articles[$id]['categories'],
            ], array_slice($ids, 0, Fixtures::PAGE_SIZE)),
            'has_more' => count($ids) > Fixtures::PAGE_SIZE,
        ];
    }

    public function readFilteredPage(array $query): array
    {
        $this->timed('read_filtered_page');
        $ids = $this->newestFirst(array_keys(array_filter(
            $this->articles,
            fn (array $article) => $article['publication_date'] >= $query['from'] && $article['publication_date'] <= $query['to'],
        )));
        $offset = ($query['page'] - 1) * Fixtures::PAGE_SIZE;

        return [
            'articles' => array_map(fn (int $id) => [
                'id' => $id,
                'title' => $this->articles[$id]['title'],
                'publication_date' => $this->articles[$id]['publication_date'],
                'categories' => $this->articles[$id]['categories'],
            ], array_slice($ids, $offset, Fixtures::PAGE_SIZE)),
            'has_more' => count($ids) > $offset + Fixtures::PAGE_SIZE,
        ];
    }

    public function readArticleList(int $page): array
    {
        $this->timed('read_article_list');
        $ids = $this->newestFirst(array_keys($this->articles));
        $offset = ($page - 1) * Fixtures::PAGE_SIZE;

        return [
            'articles' => array_map(fn (int $id) => [
                'id' => $id,
                'title' => $this->articles[$id]['title'],
                'publication_date' => $this->articles[$id]['publication_date'],
                'categories' => $this->articles[$id]['categories'],
            ], array_slice($ids, $offset, Fixtures::PAGE_SIZE)),
            'has_more' => count($ids) > $offset + Fixtures::PAGE_SIZE,
        ];
    }

    public function readCategoryDetail(string $slug): array
    {
        $this->timed('read_category_detail');
        if (! isset($this->categories[$slug])) {
            return ['category' => null, 'articles' => []];
        }

        return [
            'category' => ['name' => $this->categories[$slug], 'description' => $this->descriptions[$slug]],
            'articles' => array_map(fn (int $id) => [
                'id' => $id,
                'title' => $this->articles[$id]['title'],
                'publication_date' => $this->articles[$id]['publication_date'],
            ], $this->newestFirst(array_keys($this->copies[$slug]))),
        ];
    }

    // ---- writes --------------------------------------------------------------------------------

    public function createArticle(array $article): void
    {
        $this->timed('create_article', true);
        $id = ++$this->next;
        $this->store($id, ['slug' => ArticleWriter::slug($article['title'], $id)] + $article);
    }

    public function importArticles(array $articles): void
    {
        $this->timed('import_articles', true);
        foreach ($articles as $article) {
            $this->store(++$this->next, $article);
        }
    }

    public function renameArticle(array $rename): void
    {
        $this->timed('rename_article', true);
        $this->articles[$rename['id']]['title'] = $rename['title'];
        $this->articles[$rename['id']]['slug'] = $rename['slug'];
        if ($this->fault !== 'stale-copy') {
            foreach ($this->articles[$rename['id']]['categories'] as $slug) {
                $this->copies[$slug][$rename['id']] = $rename['title'];
            }
        }
    }

    public function prepareReassign(array $move, array $current): mixed
    {
        // the form shows what the runner expects the article to be
        return $current['categories'];
    }

    public function reassignArticle(array $move, mixed $prepared): void
    {
        $this->timed('reassign_article', true);
        $article = &$this->articles[$move['id']];
        $article['categories'] = $this->fault === 'link-order'
            // the new link goes last: the user's order of the categories is lost
            ? [...array_values(array_diff($prepared, [$move['from']])), $move['to']]
            : array_map(fn (string $slug) => $slug === $move['from'] ? $move['to'] : $slug, $prepared);
        if ($this->fault !== 'orphan') {
            unset($this->copies[$move['from']][$move['id']]);
        }
        $this->copies[$move['to']][$move['id']] = $article['title'];
    }

    public function bulkUpdateArticles(array $update): void
    {
        $this->timed('bulk_update_articles', true);
        foreach ($update['ids'] as $id) {
            $this->articles[$id]['publication_date'] = $this->fault === 'wrong-date' ? '2000-01-01 00:00:00' : $update['publication_date'];
        }
    }

    public function renameCategory(array $rename): void
    {
        $this->timed('rename_category', true);
        $this->categories[$rename['slug']] = $rename['name'];
        $this->descriptions[$rename['slug']] = $rename['description'];
        if ($this->fault === 'stale-category') {
            $this->staleCategories[$rename['slug']] = count($this->copies[$rename['slug']]);
        }
    }

    public function deleteArticle(array $delete): void
    {
        $this->timed('delete_article', true);
        $this->remove($delete['id']);
    }

    public function bulkDeleteArticles(array $delete): void
    {
        $this->timed('bulk_delete_articles', true);
        foreach ($delete['ids'] as $id) {
            $this->remove($id);
        }
    }

    private function remove(int $id): void
    {
        foreach ($this->articles[$id]['categories'] as $slug) {
            unset($this->copies[$slug][$id]);
        }
        unset($this->articles[$id]);
    }

    // ---- completion and verification -----------------------------------------------------------

    public function settle(float $startedAt): ?array
    {
        $jobs = $this->pendingJobs;
        $this->pendingJobs = 0;
        if (! $this->asynchronous) {
            return null;
        }

        return ['consistent_ms' => 10.0 * max(1, $jobs), 'jobs' => $jobs, 'job_ms' => 2.0 * $jobs];
    }

    public function state(int $id): array
    {
        $article = $this->articles[$id] ?? null;
        $copies = [];
        foreach ($this->copies as $slug => $titles) {
            if (isset($titles[$id])) {
                $copies[$slug] = $titles[$id];
            }
        }
        ksort($copies);

        return [
            'exists' => $article !== null,
            'title' => $article['title'] ?? null,
            'slug' => $article['slug'] ?? null,
            'publication_date' => $article['publication_date'] ?? null,
            'categories' => $article['categories'] ?? [],
            'copies' => $copies,
        ];
    }

    public function categoryState(string $slug): array
    {
        return ['name' => $this->categories[$slug] ?? null, 'stale_copies' => $this->staleCategories[$slug] ?? 0];
    }

    public function integrity(): array
    {
        $problems = $this->fault === 'corrupt' ? ['a link with no document on the other side'] : [];
        foreach ($this->copies as $slug => $titles) {
            foreach (array_keys($titles) as $id) {
                if (! in_array($slug, $this->articles[$id]['categories'] ?? [], true)) {
                    $problems[] = "$slug holds an orphan copy of $id";
                }
            }
        }

        return $problems;
    }

    public function explain(string $operation, mixed $input): array
    {
        return ['indexes' => ["{$operation}_index"], 'full_scan' => $this->fault === 'full-scan', 'examined' => 1, 'returned' => 1];
    }

    public function storage(): array
    {
        return ['data_bytes' => 100 * count($this->articles), 'index_bytes' => 10 * count($this->articles)];
    }

    public function environment(): array
    {
        return ['server' => 'PHP arrays'];
    }
}
