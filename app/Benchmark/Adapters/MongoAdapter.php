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
        foreach ($fixtures->categories as $category) {
            $id = new ObjectId;
            $this->categoryIds[$category['slug']] = (string) $id;
            $categories[$category['slug']] = self::categoryDocument($id, $category, $now);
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
            ), $chunk));
        }

        // pass 2: the categories, a batch at a time, with their MiniArticle copies in article order
        foreach (array_chunk($categories, self::SEED_CATEGORY_BATCH, true) as $batch) {
            foreach ($fixtures->articles as $article) {
                foreach ($article['categories'] as $slug) {
                    if (isset($batch[$slug])) {
                        $batch[$slug]['articles'][] = self::miniArticle(self::articleDocument(new ObjectId($this->articleIds[$article['id']]), $article, [], $now));
                    }
                }
            }
            $database->selectCollection('categories')->insertMany(array_values($batch));
        }
        $database->selectCollection('counters')->insertOne(['_id' => 'articles', 'seq' => count($fixtures->articles)]);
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
    public static function articleDocument(ObjectId $id, array $article, array $miniCategories, UTCDateTime $now): array
    {
        return [
            '_id' => $id,
            'title' => ['en' => $article['title']],
            'excerpt' => ['en' => $article['excerpt']],
            'content' => ['en' => $article['content']],
            'autoincrement_id' => $article['id'],
            'publication_date' => new UTCDateTime(CarbonImmutable::parse($article['publication_date'], 'UTC')),
            'slug' => ['en' => $article['slug']],
            'author' => $article['author'],
            'media_path' => $article['media_path'],
            // laravel-mongo-auto-sync 4.1 saves the document once, relationships included, then the timestamps
            'categories' => $miniCategories,
            'updated_at' => $now,
            'created_at' => $now,
        ];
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

    public function readArticleDetail(string $slug): ?array
    {
        return self::detail(Article::on($this->connection)->where('slug.en', $slug)->first());
    }

    public function readArticleById(int $id): ?array
    {
        return self::detail(Article::on($this->connection)->find($this->articleIds[$id]));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function detail(?Article $article): ?array
    {
        if ($article === null) {
            return null;
        }

        return [
            'id' => (int) $article->autoincrement_id,
            'title' => getTranslatedContent($article->title),
            'slug' => getTranslatedContent($article->slug),
            'author' => $article->author,
            'publication_date' => $article->publication_date->toDateTimeString(),
            'categories' => $article->categories->map(fn ($mini) => [
                'slug' => getTranslatedContent($mini->slug),
                'name' => getTranslatedContent($mini->name),
            ])->values()->all(),
        ];
    }

    public function readCategoryPage(string $slug): array
    {
        $category = Category::on($this->connection)->where('slug.en', $slug)->first();
        $page = Article::on($this->connection)->where('categories.slug.en', $slug)
            ->orderBy('publication_date', 'desc')
            ->orderBy('autoincrement_id', 'desc')
            ->simplePaginate(Fixtures::PAGE_SIZE, page: 1);

        return [
            'category' => $category ? getTranslatedContent($category->name) : null,
            'articles' => collect($page->items())->map(fn (Article $article) => [
                'id' => (int) $article->autoincrement_id,
                'title' => getTranslatedContent($article->title),
                'categories' => $article->categories->map(fn ($mini) => getTranslatedContent($mini->slug))->values()->all(),
            ])->all(),
            'has_more' => $page->hasMorePages(),
        ];
    }

    public function readFilteredPage(array $query): array
    {
        $page = Article::on($this->connection)
            ->whereBetween('publication_date', [CarbonImmutable::parse($query['from'], 'UTC'), CarbonImmutable::parse($query['to'], 'UTC')])
            ->orderBy('publication_date', 'desc')
            ->orderBy('autoincrement_id', 'desc')
            ->simplePaginate(Fixtures::PAGE_SIZE, page: $query['page']);

        return [
            'articles' => collect($page->items())->map(fn (Article $article) => [
                'id' => (int) $article->autoincrement_id,
                'title' => getTranslatedContent($article->title),
                'publication_date' => $article->publication_date->toDateTimeString(),
                'categories' => $article->categories->map(fn ($mini) => getTranslatedContent($mini->slug))->values()->all(),
            ])->all(),
            'has_more' => $page->hasMorePages(),
        ];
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
            'write_concern' => $writeConcern ?? 'implicit server default (the client sets no write concern)',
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
