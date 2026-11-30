<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Adapters\Adapter;
use App\Benchmark\Fixtures;

/**
 * A reference implementation for the runner tests; $fault breaks one behaviour on purpose.
 */
final class InMemoryAdapter implements Adapter
{
    /** @var array<int, array<string, mixed>> */
    private array $articles = [];

    /** @var array<string, array<int, string>> category => article id => copied title */
    private array $copies = [];

    private int $next = 0;

    public function __construct(private readonly string $name, private readonly ?string $fault = null) {}

    public function name(): string
    {
        return $this->name;
    }

    public function setUp(Fixtures $fixtures): void
    {
        $this->articles = $this->copies = [];
        foreach ($fixtures->categories as $category) {
            $this->copies[$category['slug']] = [];
        }
        foreach ($fixtures->articles as $article) {
            $this->store($article['id'], $article);
        }
        $this->next = $fixtures->articleCount;
    }

    private function store(int $id, array $article): void
    {
        $this->articles[$id] = $article;
        foreach ($article['categories'] as $slug) {
            $this->copies[$slug][$id] = $article['title'];
        }
    }

    public function startCounting(): void {}

    public function takeCounts(): array
    {
        return ['total' => 1, 'by_command' => ['op' => 1]];
    }

    public function readArticleDetail(string $slug): ?array
    {
        foreach ($this->articles as $article) {
            if ($article['slug'] === $slug) {
                if ($this->fault === 'missing') {
                    return null;
                }

                return ['id' => $article['id'], 'title' => $this->fault === 'read' ? 'other' : $article['title']];
            }
        }

        return null;
    }

    public function readCategoryPage(string $slug): array
    {
        $ids = array_keys($this->copies[$slug]);
        rsort($ids);

        return ['category' => $slug, 'articles' => array_map(fn ($id) => ['id' => $id], array_slice($ids, 0, 10)), 'has_more' => count($ids) > 10];
    }

    public function createArticle(array $article): void
    {
        $id = ++$this->next;
        $this->store($id, ['id' => $id] + $article);
    }

    public function renameArticle(array $rename): void
    {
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
        return null;
    }

    public function reassignArticle(array $move, mixed $prepared): void
    {
        $article = &$this->articles[$move['id']];
        $article['categories'] = array_map(fn ($s) => $s === $move['from'] ? $move['to'] : $s, $article['categories']);
        if ($this->fault !== 'orphan') {
            unset($this->copies[$move['from']][$move['id']]);
        }
        $this->copies[$move['to']][$move['id']] = $article['title'];
    }

    public function deleteArticle(array $delete): void
    {
        foreach ($this->articles[$delete['id']]['categories'] as $slug) {
            unset($this->copies[$slug][$delete['id']]);
        }
        unset($this->articles[$delete['id']]);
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
            'categories' => $article['categories'] ?? [],
            'copies' => $copies,
        ];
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

    public function environment(): array
    {
        return [];
    }
}
