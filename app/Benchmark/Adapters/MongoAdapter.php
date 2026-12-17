<?php

namespace App\Benchmark\Adapters;

use App\Benchmark\Fixtures;
use App\Benchmark\MongoCommandCounter;
use App\Benchmark\Targets;
use App\Models\Article;
use App\Models\Category;
use App\Support\BlogIndexes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Database;

/**
 * Shared by the MongoDB implementations that embed copies in both directions (AutoSync, synchronous
 * and queued, and the hand-written sync): identical documents, indexes and read queries (the queries
 * of HomeController, through the Eloquent models). Only the writes differ.
 */
abstract class MongoAdapter implements Adapter
{
    protected const TYPEMAP = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];

    /** Category documents seeded per pass: bounds the memory used by their embedded copies. */
    protected const SEED_CATEGORY_BATCH = 100;

    /** @var array<int, string> article number => _id */
    protected array $articleIds = [];

    /** @var array<string, string> category slug => _id */
    protected array $categoryIds = [];

    public function __construct(protected readonly string $connection, protected readonly string $databaseName) {}

    protected function database(): Database
    {
        return DB::connection($this->connection)->getDatabase();
    }

    public function activate(): void {}

    public function settle(float $startedAt): ?array
    {
        return null;
    }

    public function startCounting(): void
    {
        MongoCommandCounter::instance()->reset($this->databaseName);
    }

    public function takeCounts(): array
    {
        return MongoCommandCounter::instance()->take($this->databaseName);
    }

    public function setUp(Fixtures $fixtures): void
    {
        $this->activate();
        $database = $this->database();
        Targets::assertConnected($this->databaseName, $database->getDatabaseName());
        $database->drop();
        BlogIndexes::create($database);

        $now = new UTCDateTime;
        $this->categoryIds = [];
        $this->articleIds = [];
        $categories = [];
        $stamped = $this->stampsSources();
        foreach ($fixtures->categories as $category) {
            $id = new ObjectId;
            $this->categoryIds[$category['slug']] = (string) $id;
            $categories[$category['slug']] = self::categoryDocument($id, $category, $now) + ($stamped ? self::sourceStamp($id) : []);
        }
        foreach ($fixtures->articles as $article) {
            $this->articleIds[$article['id']] = (string) (new ObjectId);
        }

        // pass 1: the articles, with their MiniCategory copies
        foreach (array_chunk($fixtures->articles, 500) as $chunk) {
            $database->selectCollection('articles')->insertMany(array_map(fn (array $article) => self::articleDocument(
                new ObjectId($this->articleIds[$article['id']]),
                $article,
                array_map(fn (string $slug) => self::miniCategory($categories[$slug]), $article['categories']),
                $now,
                $stamped ? self::epochOf(new ObjectId($this->articleIds[$article['id']])) : null,
            ), $chunk));
        }

        // pass 2: the categories, a batch at a time, with their MiniArticle copies in article order
        foreach (array_chunk($categories, self::SEED_CATEGORY_BATCH, true) as $batch) {
            foreach ($fixtures->articles as $article) {
                foreach ($article['categories'] as $slug) {
                    if (isset($batch[$slug])) {
                        $articleId = new ObjectId($this->articleIds[$article['id']]);
                        $batch[$slug]['articles'][] = self::miniArticle(self::articleDocument($articleId, $article, [], $now));
                        if ($stamped) {
                            $batch[$slug]['_sync_refs'][] = self::copyStamp($articleId);
                        }
                    }
                }
            }
            $database->selectCollection('categories')->insertMany(array_values($batch));
        }
        $database->selectCollection('counters')->insertOne(['_id' => 'articles', 'seq' => count($fixtures->articles)]);
    }

    /**
     * Whether the seeded documents carry the bookkeeping laravel-mongo-auto-sync (4.2+) stores: the revision and
     * incarnation of every source, and on a target the stamp of every copy it holds. The package writes them on
     * insert; the hand-written copies do without.
     */
    protected function stampsSources(): bool
    {
        return false;
    }

    /**
     * A stable incarnation for a seeded source (the package draws a random one; it is only compared for equality).
     */
    public static function epochOf(ObjectId $id): string
    {
        return substr(hash('sha256', 'epoch:'.$id), 0, 16);
    }

    /**
     * The revision and incarnation of a newly inserted source.
     *
     * @return array{_sync_revision: int, _sync_epoch: string}
     */
    public static function sourceStamp(ObjectId $id): array
    {
        return ['_sync_revision' => 1, '_sync_epoch' => self::epochOf($id)];
    }

    /**
     * The stamp a category stores for the copy of an article it holds (SyncStamp: method, source, revision,
     * incarnation, state present).
     *
     * @return array{m: string, id: string, r: int, e: string, s: int}
     */
    public static function copyStamp(ObjectId $articleId): array
    {
        return ['m' => 'articles', 'id' => (string) $articleId, 'r' => 1, 'e' => self::epochOf($articleId), 's' => 1];
    }

    /**
     * @param  array{slug: string, name: string, description: string, media_path: string}  $category
     * @return array<string, mixed>
     */
    public static function categoryDocument(ObjectId $id, array $category, UTCDateTime $now): array
    {
        return [
            '_id' => $id,
            'name' => ['en' => $category['name']],
            'slug' => ['en' => $category['slug']],
            'description' => ['en' => $category['description']],
            'media_path' => $category['media_path'],
            'updated_at' => $now,
            'created_at' => $now,
            'articles' => [],
        ];
    }

    /**
     * The document storeWithSync() writes for an article (same fields, order and types).
     *
     * @param  array<string, mixed>  $article
     * @param  list<array<string, mixed>>  $miniCategories
     * @return array<string, mixed>
     */
    public static function articleDocument(ObjectId $id, array $article, array $miniCategories, UTCDateTime $now, ?string $epoch = null): array
    {
        $document = [
            '_id' => $id,
            'title' => ['en' => $article['title']],
            'excerpt' => ['en' => $article['excerpt']],
            'content' => ['en' => $article['content']],
            'autoincrement_id' => $article['id'],
            'publication_date' => new UTCDateTime(CarbonImmutable::parse($article['publication_date'], 'UTC')),
            'slug' => ['en' => $article['slug']],
            'author' => $article['author'],
            'media_path' => $article['media_path'],
            // laravel-mongo-auto-sync saves the document once: relationships, its revision and incarnation (4.2+),
            // then the timestamps
            'categories' => $miniCategories,
        ];
        if ($epoch !== null) {
            $document += ['_sync_revision' => 1, '_sync_epoch' => $epoch];
        }

        return $document + ['updated_at' => $now, 'created_at' => $now];
    }

    /**
     * MiniCategory: what Article.categories holds for one category.
     *
     * @param  array<string, mixed>  $category  a category document
     * @return array<string, mixed>
     */
    public static function miniCategory(array $category): array
    {
        return [
            'ref_id' => (string) $category['_id'],
            'name' => $category['name'],
            'slug' => $category['slug'],
            'description' => $category['description'],
            'img_path' => $category['media_path'],
        ];
    }

    /**
     * MiniArticle: what Category.articles holds for one article.
     *
     * @param  array<string, mixed>  $article  an article document
     * @return array<string, mixed>
     */
    public static function miniArticle(array $article): array
    {
        return [
            'ref_id' => (string) $article['_id'],
            'title' => $article['title'],
            'excerpt' => $article['excerpt'],
            'content' => $article['content'],
            'autoincrement_id' => $article['autoincrement_id'],
            'publication_date' => $article['publication_date'],
            'slug' => $article['slug'],
        ];
    }

    // ---- reads: the HomeController queries --------------------------------------------------
    //
    // Through the laravel-mongodb query builder, as the MongoDB refs and MySQL implementations read: the article
    // detail reads the whole document (as they read the whole row), the pages read only the fields they show.
    // The same access layer everywhere, so a difference between the implementations comes from the data model,
    // not from Eloquent hydration.

    private function articles(): \MongoDB\Laravel\Query\Builder
    {
        /** @var \MongoDB\Laravel\Query\Builder */
        return DB::connection($this->connection)->table('articles');
    }

    public function readArticleDetail(string $slug): ?array
    {
        return self::detail($this->articles()->where('slug.en', $slug)->first());
    }

    public function readArticleById(int $id): ?array
    {
        return self::detail($this->articles()->where('_id', new ObjectId($this->articleIds[$id]))->first());
    }

    /**
     * @param  array<string, mixed>|object|null  $article
     * @return array<string, mixed>|null
     */
    private static function detail(array|object|null $article): ?array
    {
        if ($article === null) {
            return null;
        }
        $article = (array) $article;

        return [
            'id' => (int) $article['autoincrement_id'],
            'title' => $article['title']['en'],
            'slug' => $article['slug']['en'],
            'author' => $article['author'],
            'publication_date' => self::date($article['publication_date']),
            'categories' => array_map(fn (array $mini) => [
                'slug' => $mini['slug']['en'],
                'name' => $mini['name']['en'],
            ], array_values($article['categories'] ?? [])),
        ];
    }

    public function readCategoryPage(string $slug): array
    {
        $category = DB::connection($this->connection)->table('categories')->where('slug.en', $slug)->first(['name']);
        $rows = $this->articles()->where('categories.slug.en', $slug)
            ->orderBy('publication_date', 'desc')
            ->orderBy('autoincrement_id', 'desc')
            ->limit(Fixtures::PAGE_SIZE + 1)
            ->get(['autoincrement_id', 'title', 'categories.slug'])->map(fn ($row) => (array) $row)->all();

        return [
            'category' => $category === null ? null : ((array) $category)['name']['en'],
            ...self::page($rows, false),
        ];
    }

    public function readFilteredPage(array $query): array
    {
        $rows = $this->articles()
            ->whereBetween('publication_date', [CarbonImmutable::parse($query['from'], 'UTC'), CarbonImmutable::parse($query['to'], 'UTC')])
            ->orderBy('publication_date', 'desc')
            ->orderBy('autoincrement_id', 'desc')
            ->skip(($query['page'] - 1) * Fixtures::PAGE_SIZE)
            ->limit(Fixtures::PAGE_SIZE + 1)
            ->get(['autoincrement_id', 'title', 'publication_date', 'categories.slug'])->map(fn ($row) => (array) $row)->all();

        return self::page($rows, true);
    }

    public function readArticleList(int $page): array
    {
        $rows = $this->articles()
            ->orderBy('publication_date', 'desc')
            ->orderBy('autoincrement_id', 'desc')
            ->skip(($page - 1) * Fixtures::PAGE_SIZE)
            ->limit(Fixtures::PAGE_SIZE + 1)
            ->get(['autoincrement_id', 'title', 'publication_date', 'categories.slug'])->map(fn ($row) => (array) $row)->all();

        return self::page($rows, true);
    }

    /**
     * One query: the category document holds a MiniArticle copy of every article that links to it.
     */
    public function readCategoryDetail(string $slug): array
    {
        $category = DB::connection($this->connection)->table('categories')->where('slug.en', $slug)
            ->first(['name', 'description', 'articles.autoincrement_id', 'articles.title', 'articles.publication_date']);
        if ($category === null) {
            return ['category' => null, 'articles' => []];
        }
        $category = (array) $category;
        $articles = array_map(fn (array $mini) => [
            'id' => (int) $mini['autoincrement_id'],
            'title' => $mini['title']['en'],
            'publication_date' => self::date($mini['publication_date']),
        ], array_values($category['articles'] ?? []));
        // the copies are kept in link order: the screen shows them newest first
        usort($articles, fn (array $a, array $b) => [$b['publication_date'], $b['id']] <=> [$a['publication_date'], $a['id']]);

        return [
            'category' => ['name' => $category['name']['en'], 'description' => $category['description']['en']],
            'articles' => $articles,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows  up to one more than a page: the extra row only tells whether a next page exists
     * @return array{articles: list<array<string, mixed>>, has_more: bool}
     */
    private static function page(array $rows, bool $withDate): array
    {
        return [
            'articles' => array_map(fn (array $row) => [
                'id' => (int) $row['autoincrement_id'],
                'title' => $row['title']['en'],
                ...($withDate ? ['publication_date' => self::date($row['publication_date'])] : []),
                'categories' => array_map(fn (array $mini) => $mini['slug']['en'], array_values($row['categories'] ?? [])),
            ], array_slice($rows, 0, Fixtures::PAGE_SIZE)),
            'has_more' => count($rows) > Fixtures::PAGE_SIZE,
        ];
    }

    private static function date(mixed $date): string
    {
        return CarbonImmutable::instance($date instanceof UTCDateTime ? $date->toDateTime() : $date)->utc()->toDateTimeString();
    }

    // ---- verification (never timed) ---------------------------------------------------------

    public function state(int $id): array
    {
        $database = $this->database();
        $article = $database->selectCollection('articles')->findOne(
            ['autoincrement_id' => $id],
            ['projection' => ['title' => 1, 'slug' => 1, 'publication_date' => 1, 'categories.slug' => 1]] + self::TYPEMAP,
        );
        $copies = [];

        $ref = $this->articleIds[$id] ?? null;
        if ($ref !== null) {
            $cursor = $database->selectCollection('categories')->find(
                ['articles.ref_id' => $ref],
                ['projection' => ['slug' => 1, 'articles.ref_id' => 1, 'articles.title' => 1, 'articles.publication_date' => 1]] + self::TYPEMAP,
            );
            foreach ($cursor as $category) {
                $mine = array_values(array_filter($category['articles'], fn (array $copy) => $copy['ref_id'] === $ref));
                $copies[$category['slug']['en']] = match (true) {
                    count($mine) > 1 => '#duplicate',
                    $article !== null && $mine[0]['publication_date'] != $article['publication_date'] => '#stale-date',
                    default => $mine[0]['title']['en'],
                };
            }
        }
        ksort($copies);

        return [
            'exists' => $article !== null,
            'title' => $article['title']['en'] ?? null,
            'slug' => $article['slug']['en'] ?? null,
            'publication_date' => isset($article['publication_date']) ? self::dateString($article['publication_date']) : null,
            'categories' => array_map(fn (array $mini) => $mini['slug']['en'], $article['categories'] ?? []),
            'copies' => $copies,
        ];
    }

    protected static function dateString(UTCDateTime $date): string
    {
        return CarbonImmutable::instance($date->toDateTime())->utc()->toDateTimeString();
    }

    public function categoryState(string $slug): array
    {
        $database = $this->database();
        $category = $database->selectCollection('categories')->findOne(['slug.en' => $slug], ['projection' => ['name' => 1, 'description' => 1]] + self::TYPEMAP);
        $name = $category['name']['en'] ?? null;

        return [
            'name' => $name,
            'stale_copies' => $database->selectCollection('articles')->countDocuments(['categories' => ['$elemMatch' => [
                'slug.en' => $slug,
                '$or' => [['name.en' => ['$ne' => $name]], ['description.en' => ['$ne' => $category['description']['en'] ?? null]]],
            ]]]),
        ];
    }

    public function integrity(): array
    {
        $database = $this->database();
        $problems = [];
        $categories = [];
        $copiesByCategory = [];
        $cursor = $database->selectCollection('categories')->find([], ['projection' => [
            'name' => 1, 'slug' => 1, 'description' => 1, 'media_path' => 1,
            'articles.ref_id' => 1, 'articles.title' => 1, 'articles.slug' => 1, 'articles.publication_date' => 1,
        ]] + self::TYPEMAP);
        foreach ($cursor as $category) {
            $id = (string) $category['_id'];
            $copiesByCategory[$id] = $category['articles'];
            unset($category['articles']);
            $categories[$id] = $category;
        }

        $linkedBy = [];
        $cursor = $database->selectCollection('articles')->find([], ['projection' => [
            'title' => 1, 'slug' => 1, 'publication_date' => 1, 'autoincrement_id' => 1, 'categories' => 1,
        ]] + self::TYPEMAP);
        foreach ($cursor as $article) {
            $id = (string) $article['_id'];
            foreach ($article['categories'] as $mini) {
                $linkedBy[$mini['ref_id']][$id] = $article;
                $category = $categories[$mini['ref_id']] ?? null;
                if ($category === null) {
                    $problems[] = "article {$article['autoincrement_id']} links a missing category {$mini['ref_id']}";

                    continue;
                }
                if ($mini['name'] !== $category['name'] || $mini['slug'] !== $category['slug']
                    || $mini['description'] !== $category['description'] || $mini['img_path'] !== $category['media_path']) {
                    $problems[] = "article {$article['autoincrement_id']} holds a stale copy of {$category['slug']['en']}";
                }
            }
        }

        foreach ($copiesByCategory as $categoryId => $copies) {
            $slug = $categories[$categoryId]['slug']['en'];
            $seen = [];
            foreach ($copies as $copy) {
                $article = $linkedBy[$categoryId][$copy['ref_id']] ?? null;
                if ($article === null) {
                    $problems[] = "category $slug holds an orphan copy {$copy['ref_id']}";

                    continue;
                }
                $seen[$copy['ref_id']] = ($seen[$copy['ref_id']] ?? 0) + 1;
                if ($copy['title'] !== $article['title'] || $copy['slug'] !== $article['slug'] || $copy['publication_date'] != $article['publication_date']) {
                    $problems[] = "category $slug holds a stale copy of article {$article['autoincrement_id']}";
                }
            }
            foreach ($linkedBy[$categoryId] ?? [] as $articleId => $article) {
                if (($seen[$articleId] ?? 0) !== 1) {
                    $problems[] = sprintf('category %s holds %d copies of article %d', $slug, $seen[$articleId] ?? 0, $article['autoincrement_id']);
                }
            }
        }

        return $problems;
    }

    /**
     * The find command behind a read, as the Eloquent query sends it.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>} collection, filter, options
     */
    protected function readQuery(string $operation, mixed $input): array
    {
        $order = ['publication_date' => -1, 'autoincrement_id' => -1];

        return match ($operation) {
            'read_article_detail' => ['articles', ['slug.en' => $input], ['limit' => 1]],
            'read_article_by_id' => ['articles', ['_id' => new ObjectId($this->articleIds[$input])], ['limit' => 1]],
            'read_category_page' => ['articles', ['categories.slug.en' => $input], ['sort' => $order, 'limit' => Fixtures::PAGE_SIZE + 1]],
            'read_filtered_page' => ['articles', ['publication_date' => [
                '$gte' => new UTCDateTime(CarbonImmutable::parse($input['from'], 'UTC')),
                '$lte' => new UTCDateTime(CarbonImmutable::parse($input['to'], 'UTC')),
            ]], ['sort' => $order, 'skip' => ($input['page'] - 1) * Fixtures::PAGE_SIZE, 'limit' => Fixtures::PAGE_SIZE + 1]],
            'read_article_list' => ['articles', [], ['sort' => $order, 'skip' => ($input - 1) * Fixtures::PAGE_SIZE, 'limit' => Fixtures::PAGE_SIZE + 1]],
            'read_category_detail' => ['categories', ['slug.en' => $input], ['limit' => 1]],
        };
    }

    public function explain(string $operation, mixed $input): array
    {
        [$collection, $filter, $options] = $this->readQuery($operation, $input);

        return MongoExplain::run($this->database(), $collection, $filter, $options);
    }

    public function storage(): array
    {
        $stats = $this->database()->command(['dbStats' => 1], self::TYPEMAP)->toArray()[0];

        return ['data_bytes' => (int) $stats['dataSize'], 'index_bytes' => (int) $stats['indexSize']];
    }

    public function environment(): array
    {
        $this->activate();
        $admin = DB::connection($this->connection)->getClient()->selectDatabase('admin');
        $build = $admin->command(['buildInfo' => 1], self::TYPEMAP)->toArray()[0];
        $hello = $admin->command(['hello' => 1], self::TYPEMAP)->toArray()[0];
        try {
            // a standalone server rejects getDefaultRWConcern: the client then sets no write concern
            $writeConcern = $admin->command(['getDefaultRWConcern' => 1], self::TYPEMAP)->toArray()[0]['defaultWriteConcern'] ?? null;
        } catch (\Throwable) {
            $writeConcern = null;
        }

        return [
            'server' => 'MongoDB '.$build['version'],
            'topology' => isset($hello['setName']) ? 'replica set '.$hello['setName'] : 'standalone',
            'write_concern' => $writeConcern ?? 'not reported (getDefaultRWConcern unavailable)',
            'client_write_concern' => ($clientConcern = DB::connection($this->connection)->getClient()->getWriteConcern())->isDefault() ? 'none set' : array_filter(['w' => $clientConcern->getW(), 'j' => $clientConcern->getJournal()], fn ($v) => $v !== null),
            'read_preference' => 'primary',
            'database' => $this->databaseName,
            'indexes' => $this->indexes(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function indexes(): array
    {
        return BlogIndexes::definitions();
    }
}
