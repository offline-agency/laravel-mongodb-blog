<?php

namespace App\Benchmark\Adapters;

use App\Benchmark\Fixtures;
use App\Benchmark\Targets;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * The relational baseline: articles, categories and an indexed article_category pivot.
 * Nothing is copied, so a write touches one row (or the pivot) and the reads join.
 */
final class MySqlAdapter implements Adapter
{
    /** @var array<string, int> */
    private array $statements = [];

    private bool $counting = false;

    /** @var array<string, int> category slug => id */
    private array $categoryIds = [];

    private bool $listening = false;

    public function __construct(private readonly string $databaseName) {}

    public function name(): string
    {
        return 'mysql';
    }

    public function description(): string
    {
        return 'MySQL, Laravel query builder on normalised tables with an indexed article_category pivot';
    }

    public function activate(): void {}

    public function settle(float $startedAt): ?array
    {
        return null;
    }

    private function db(): Connection
    {
        return DB::connection('benchmark_mysql');
    }

    public function startCounting(): void
    {
        $this->statements = [];
        $this->counting = true;
    }

    public function takeCounts(): array
    {
        $this->counting = false;
        $byStatement = $this->statements;
        ksort($byStatement);
        $this->statements = [];

        return ['total' => array_sum($byStatement), 'by_command' => $byStatement];
    }

    private function listen(): void
    {
        if ($this->listening) {
            return;
        }
        $this->listening = true;
        $count = function (string $kind, string $connection): void {
            if ($this->counting && $connection === 'benchmark_mysql') {
                $this->statements[$kind] = ($this->statements[$kind] ?? 0) + 1;
            }
        };
        $this->db()->listen(fn (QueryExecuted $query) => $count(strtolower(strtok(ltrim($query->sql), ' ')), $query->connectionName));
        Event::listen(TransactionBeginning::class, fn ($event) => $count('begin', $event->connectionName));
        Event::listen(TransactionCommitted::class, fn ($event) => $count('commit', $event->connectionName));
        Event::listen(TransactionRolledBack::class, fn ($event) => $count('rollback', $event->connectionName));
    }

    public function setUp(Fixtures $fixtures): void
    {
        Targets::assertConnected($this->databaseName, $this->db()->getDatabaseName());
        $this->listen();
        $schema = $this->db()->getSchemaBuilder();

        $schema->dropIfExists('comments');
        $schema->dropIfExists('article_category');
        $schema->dropIfExists('articles');
        $schema->dropIfExists('categories');

        $schema->create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('name', 120);
            $table->string('description', 1000);
            $table->string('media_path', 200);
            $table->timestamps();
        });
        $schema->create('articles', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 255)->unique();
            $table->string('title', 255);
            $table->string('excerpt', 500);
            $table->mediumText('content');
            $table->string('author', 120);
            $table->string('media_path', 200);
            $table->dateTime('publication_date');
            $table->timestamps();
            $table->index(['publication_date', 'id']);
        });
        $schema->create('article_category', function (Blueprint $table) {
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->primary(['article_id', 'category_id']);
            $table->index(['category_id', 'article_id']);
        });
        $schema->create('comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->string('author', 60);
            $table->string('body', 1000);
            $table->timestamps();
        });

        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $this->categoryIds = [];
        foreach ($fixtures->categories as $i => $category) {
            $this->categoryIds[$category['slug']] = $i + 1;
        }
        $this->db()->table('categories')->insert(array_map(fn (array $category) => [
            'id' => $this->categoryIds[$category['slug']],
            'slug' => $category['slug'],
            'name' => $category['name'],
            'description' => $category['description'],
            'media_path' => $category['media_path'],
            'created_at' => $now,
            'updated_at' => $now,
        ], $fixtures->categories));

        foreach (array_chunk($fixtures->articles, 200) as $chunk) {
            $this->db()->table('articles')->insert(array_map(fn (array $article) => $this->articleRow($article, $now) + ['id' => $article['id']], $chunk));
            $this->db()->table('article_category')->insert(array_merge(...array_map(fn (array $article) => $this->pivotRows($article['id'], $article['categories']), $chunk)));
        }
        $this->db()->statement('ANALYZE TABLE articles, categories, article_category');
    }

    /**
     * @param  array<string, mixed>  $article
     * @return array<string, mixed>
     */
    private function articleRow(array $article, string $now): array
    {
        return [
            'slug' => $article['slug'],
            'title' => $article['title'],
            'excerpt' => $article['excerpt'],
            'content' => $article['content'],
            'author' => $article['author'],
            'media_path' => $article['media_path'],
            'publication_date' => $article['publication_date'],
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * @param  list<string>  $slugs
     * @return list<array{article_id: int, category_id: int, position: int}>
     */
    private function pivotRows(int $articleId, array $slugs): array
    {
        return array_map(fn (string $slug, int $position) => [
            'article_id' => $articleId,
            'category_id' => $this->categoryIds[$slug],
            'position' => $position,
        ], $slugs, array_keys($slugs));
    }

    // ---- timed operations -------------------------------------------------------------------

    public function readArticleDetail(string $slug): ?array
    {
        return $this->detail($this->db()->table('articles')->where('slug', $slug)->first());
    }

    public function readArticleById(int $id): ?array
    {
        return $this->detail($this->db()->table('articles')->find($id));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function detail(?object $article): ?array
    {
        if ($article === null) {
            return null;
        }

        return [
            'id' => (int) $article->id,
            'title' => $article->title,
            'slug' => $article->slug,
            'author' => $article->author,
            'publication_date' => $article->publication_date,
            'categories' => $this->db()->table('article_category')
                ->join('categories', 'categories.id', '=', 'article_category.category_id')
                ->where('article_category.article_id', $article->id)
                ->orderBy('article_category.position')
                ->get(['categories.slug', 'categories.name'])
                ->map(fn ($row) => ['slug' => $row->slug, 'name' => $row->name])->all(),
        ];
    }

    public function readCategoryPage(string $slug): array
    {
        $category = $this->db()->table('categories')->where('slug', $slug)->first();
        $rows = $category === null ? collect() : $this->db()->table('article_category')
            ->join('articles', 'articles.id', '=', 'article_category.article_id')
            ->where('article_category.category_id', $category->id)
            ->orderByDesc('articles.publication_date')
            ->orderByDesc('articles.id')
            ->limit(11)
            ->get(['articles.id', 'articles.title', 'articles.slug', 'articles.excerpt', 'articles.author', 'articles.publication_date']);

        $page = $rows->take(10);
        $links = $page->isEmpty() ? collect() : $this->db()->table('article_category')
            ->join('categories', 'categories.id', '=', 'article_category.category_id')
            ->whereIn('article_category.article_id', $page->pluck('id'))
            ->orderBy('article_category.article_id')
            ->orderBy('article_category.position')
            ->get(['article_category.article_id', 'categories.slug', 'categories.name'])
            ->groupBy('article_id');

        return [
            'category' => $category?->name,
            'articles' => $page->map(fn ($row) => [
                'id' => (int) $row->id,
                'title' => $row->title,
                'categories' => ($links[$row->id] ?? collect())->pluck('slug')->all(),
            ])->values()->all(),
            'has_more' => $rows->count() > 10,
        ];
    }

    public function readFilteredPage(array $query): array
    {
        $rows = $this->db()->table('articles')
            ->whereBetween('publication_date', [$query['from'], $query['to']])
            ->orderByDesc('publication_date')
            ->orderByDesc('id')
            ->offset(($query['page'] - 1) * Fixtures::PAGE_SIZE)
            ->limit(Fixtures::PAGE_SIZE + 1)
            ->get(['id', 'title', 'publication_date']);
        $page = $rows->take(Fixtures::PAGE_SIZE);
        $links = $this->categorySlugsOf($page->pluck('id')->all());

        return [
            'articles' => $page->map(fn ($row) => [
                'id' => (int) $row->id,
                'title' => $row->title,
                'publication_date' => $row->publication_date,
                'categories' => $links[$row->id] ?? [],
            ])->values()->all(),
            'has_more' => $rows->count() > Fixtures::PAGE_SIZE,
        ];
    }

    public function readArticleList(int $page): array
    {
        $rows = $this->db()->table('articles')
            ->orderByDesc('publication_date')
            ->orderByDesc('id')
            ->offset(($page - 1) * Fixtures::PAGE_SIZE)
            ->limit(Fixtures::PAGE_SIZE + 1)
            ->get(['id', 'title', 'publication_date']);
        $page = $rows->take(Fixtures::PAGE_SIZE);
        $links = $this->categorySlugsOf($page->pluck('id')->all());

        return [
            'articles' => $page->map(fn ($row) => [
                'id' => (int) $row->id,
                'title' => $row->title,
                'publication_date' => $row->publication_date,
                'categories' => $links[$row->id] ?? [],
            ])->values()->all(),
            'has_more' => $rows->count() > Fixtures::PAGE_SIZE,
        ];
    }

    /**
     * Two statements: the category row, then its articles through the pivot.
     */
    public function readCategoryDetail(string $slug): array
    {
        $category = $this->db()->table('categories')->where('slug', $slug)->first(['id', 'name', 'description']);
        if ($category === null) {
            return ['category' => null, 'articles' => []];
        }

        return [
            'category' => ['name' => $category->name, 'description' => $category->description],
            'articles' => $this->db()->table('article_category')
                ->join('articles', 'articles.id', '=', 'article_category.article_id')
                ->where('article_category.category_id', $category->id)
                ->orderByDesc('articles.publication_date')
                ->orderByDesc('articles.id')
                ->get(['articles.id', 'articles.title', 'articles.publication_date'])
                ->map(fn ($row) => ['id' => (int) $row->id, 'title' => $row->title, 'publication_date' => $row->publication_date])
                ->values()->all(),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, list<string>> article id => category slugs in the user's order
     */
    private function categorySlugsOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->db()->table('article_category')
            ->join('categories', 'categories.id', '=', 'article_category.category_id')
            ->whereIn('article_category.article_id', $ids)
            ->orderBy('article_category.article_id')
            ->orderBy('article_category.position')
            ->get(['article_category.article_id', 'categories.slug'])
            ->groupBy('article_id')
            ->map(fn ($rows) => $rows->pluck('slug')->all())
            ->all();
    }

    public function createArticle(array $article): void
    {
        $categoryIds = array_map(fn (string $slug) => $this->categoryIds[$slug], $article['categories']);

        $this->db()->transaction(function () use ($article, $categoryIds) {
            $now = CarbonImmutable::now('UTC')->toDateTimeString();
            $id = $this->db()->table('articles')->insertGetId($this->articleRow(['slug' => 'pending-'.uniqid()] + $article, $now));
            // the slug carries the number, known once the row exists
            $this->db()->table('articles')->where('id', $id)->update(['slug' => \Illuminate\Support\Str::slug($article['title']).'-'.$id]);
            $this->db()->table('article_category')->insert(array_map(
                fn (int $categoryId, int $position) => ['article_id' => $id, 'category_id' => $categoryId, 'position' => $position],
                $categoryIds,
                array_keys($categoryIds),
            ));
        });
    }

    public function importArticles(array $articles): void
    {
        $this->db()->transaction(function () use ($articles) {
            $now = CarbonImmutable::now('UTC')->toDateTimeString();
            $this->db()->table('articles')->insert(array_map(fn (array $article) => $this->articleRow($article, $now), $articles));
            // the slugs are unique: one query gives the new ids
            $ids = $this->db()->table('articles')->whereIn('slug', array_column($articles, 'slug'))->pluck('id', 'slug');
            $this->db()->table('article_category')->insert(array_merge(...array_map(
                fn (array $article) => $this->pivotRows((int) $ids[$article['slug']], $article['categories']),
                $articles,
            )));
        });
    }

    public function renameArticle(array $rename): void
    {
        $this->db()->table('articles')->where('id', $rename['id'])->update([
            'title' => $rename['title'],
            'slug' => $rename['slug'],
            'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
        ]);
    }

    public function prepareReassign(array $move, array $current): mixed
    {
        return null;
    }

    public function reassignArticle(array $move, mixed $prepared): void
    {
        $this->db()->table('article_category')
            ->where('article_id', $move['id'])
            ->where('category_id', $this->categoryIds[$move['from']])
            ->update(['category_id' => $this->categoryIds[$move['to']]]);
    }

    public function bulkUpdateArticles(array $update): void
    {
        $this->db()->table('articles')->whereIn('id', $update['ids'])->update([
            'publication_date' => $update['publication_date'],
            'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
        ]);
    }

    public function renameCategory(array $rename): void
    {
        $this->db()->table('categories')->where('id', $this->categoryIds[$rename['slug']])->update([
            'name' => $rename['name'],
            'description' => $rename['description'],
            'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
        ]);
    }

    public function bulkDeleteArticles(array $delete): void
    {
        $this->db()->table('articles')->whereIn('id', $delete['ids'])->delete();
    }

    public function deleteArticle(array $delete): void
    {
        // the pivot rows and the comments go with the article (ON DELETE CASCADE)
        $this->db()->table('articles')->where('id', $delete['id'])->delete();
    }

    // ---- verification (never timed) ---------------------------------------------------------

    public function state(int $id): array
    {
        $article = $this->db()->table('articles')->where('id', $id)->first();
        $slugs = $this->db()->table('article_category')
            ->join('categories', 'categories.id', '=', 'article_category.category_id')
            ->where('article_category.article_id', $id)
            ->orderBy('article_category.position')
            ->pluck('categories.slug')->all();
        $copies = $article === null ? [] : array_fill_keys($slugs, $article->title);
        ksort($copies);

        return [
            'exists' => $article !== null,
            'title' => $article?->title,
            'slug' => $article?->slug,
            'publication_date' => $article?->publication_date,
            'categories' => $slugs,
            'copies' => $copies,
        ];
    }

    public function categoryState(string $slug): array
    {
        // nothing is copied: a join cannot be stale
        return ['name' => $this->db()->table('categories')->where('slug', $slug)->value('name'), 'stale_copies' => 0];
    }

    public function integrity(): array
    {
        $orphans = $this->db()->table('article_category')
            ->leftJoin('articles', 'articles.id', '=', 'article_category.article_id')
            ->leftJoin('categories', 'categories.id', '=', 'article_category.category_id')
            ->whereNull('articles.id')->orWhereNull('categories.id')
            ->count();

        return $orphans === 0 ? [] : ["$orphans pivot rows point at a missing row"];
    }

    public function explain(string $operation, mixed $input): array
    {
        $query = match ($operation) {
            'read_article_detail' => $this->db()->table('articles')->where('slug', $input)->limit(1),
            'read_article_by_id' => $this->db()->table('articles')->where('id', $input)->limit(1),
            'read_category_page' => $this->db()->table('article_category')
                ->join('articles', 'articles.id', '=', 'article_category.article_id')
                ->where('article_category.category_id', $this->categoryIds[$input])
                ->orderByDesc('articles.publication_date')->orderByDesc('articles.id')->limit(Fixtures::PAGE_SIZE + 1),
            'read_filtered_page' => $this->db()->table('articles')
                ->whereBetween('publication_date', [$input['from'], $input['to']])
                ->orderByDesc('publication_date')->orderByDesc('id')
                ->offset(($input['page'] - 1) * Fixtures::PAGE_SIZE)->limit(Fixtures::PAGE_SIZE + 1),
            'read_article_list' => $this->db()->table('articles')
                ->orderByDesc('publication_date')->orderByDesc('id')
                ->offset(($input - 1) * Fixtures::PAGE_SIZE)->limit(Fixtures::PAGE_SIZE + 1),
            // the second statement, the one that grows with the category
            'read_category_detail' => $this->db()->table('article_category')
                ->join('articles', 'articles.id', '=', 'article_category.article_id')
                ->where('article_category.category_id', $this->categoryIds[$input])
                ->orderByDesc('articles.publication_date')->orderByDesc('articles.id'),
        };
        $rows = collect($this->db()->select('EXPLAIN '.$query->toSql(), $query->getBindings()));

        return [
            'indexes' => $rows->pluck('key')->filter()->values()->all(),
            // type ALL: every row of the table is read
            'full_scan' => $rows->contains(fn ($row) => $row->type === 'ALL'),
            'examined' => (int) $rows->sum('rows'),
            'returned' => null,
        ];
    }

    public function storage(): array
    {
        $this->db()->statement('ANALYZE TABLE articles, categories, article_category, comments');
        $sizes = $this->db()->selectOne(
            'SELECT SUM(data_length) AS data_bytes, SUM(index_length) AS index_bytes FROM information_schema.TABLES WHERE table_schema = ?',
            [$this->databaseName],
        );

        return ['data_bytes' => (int) $sizes->data_bytes, 'index_bytes' => (int) $sizes->index_bytes];
    }

    public function environment(): array
    {
        $variables = collect($this->db()->select("SHOW VARIABLES WHERE Variable_name IN ('version', 'innodb_flush_log_at_trx_commit', 'sync_binlog', 'transaction_isolation', 'innodb_buffer_pool_size', 'log_bin')"))
            ->mapWithKeys(fn ($row) => [$row->Variable_name => $row->Value]);

        return [
            'server' => 'MySQL '.$variables['version'],
            'engine' => 'InnoDB',
            'durability' => [
                'innodb_flush_log_at_trx_commit' => $variables['innodb_flush_log_at_trx_commit'] ?? null,
                'sync_binlog' => $variables['sync_binlog'] ?? null,
                'log_bin' => $variables['log_bin'] ?? null,
            ],
            'transaction_isolation' => $variables['transaction_isolation'] ?? null,
            'innodb_buffer_pool_size' => (int) ($variables['innodb_buffer_pool_size'] ?? 0),
            'database' => $this->databaseName,
            'indexes' => [
                'articles' => ['PRIMARY (id)', 'UNIQUE (slug)', '(publication_date, id)'],
                'categories' => ['PRIMARY (id)', 'UNIQUE (slug)'],
                'article_category' => ['PRIMARY (article_id, category_id)', '(category_id, article_id)', 'FK cascade to articles and categories'],
                'comments' => ['PRIMARY (id)', 'FK (article_id) cascade'],
            ],
        ];
    }
}
