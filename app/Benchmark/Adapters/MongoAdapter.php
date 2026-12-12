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
 * Shared by the two MongoDB implementations: identical documents, indexes and read queries
 * (the queries of HomeController, through the Eloquent models). Only the writes differ.
 */
abstract class MongoAdapter implements Adapter
{
    protected const TYPEMAP = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];

    /** @var array<int, string> article number => _id */
    protected array $articleIds = [];

    /** @var array<string, string> category slug => _id */
    protected array $categoryIds = [];

    public function __construct(protected readonly string $connection, protected readonly string $databaseName) {}

    protected function database(): Database
    {
        return DB::connection($this->connection)->getDatabase();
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
            $categories[$category['slug']] = [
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

        $articles = [];
        foreach ($fixtures->articles as $article) {
            $id = new ObjectId;
            $this->articleIds[$article['id']] = (string) $id;
            $articles[] = self::articleDocument($id, $article, array_map(
                fn (string $slug) => self::miniCategory($categories[$slug]),
                $article['categories'],
            ), $now);
            foreach ($article['categories'] as $slug) {
                $categories[$slug]['articles'][] = self::miniArticle(end($articles));
            }
        }

        $database->selectCollection('categories')->insertMany(array_values($categories));
        foreach (array_chunk($articles, 200) as $chunk) {
            $database->selectCollection('articles')->insertMany($chunk);
        }
        $database->selectCollection('counters')->insertOne(['_id' => 'articles', 'seq' => count($fixtures->articles)]);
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
        $article = Article::on($this->connection)->where('slug.en', $slug)->first();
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
            ->simplePaginate(10, page: 1);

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

    // ---- verification (never timed) ---------------------------------------------------------

    public function state(int $id): array
    {
        $database = $this->database();
        $article = $database->selectCollection('articles')->findOne(['autoincrement_id' => $id], self::TYPEMAP);
        $copies = [];

        $ref = $this->articleIds[$id] ?? null;
        if ($ref !== null) {
            foreach ($database->selectCollection('categories')->find(['articles.ref_id' => $ref], self::TYPEMAP) as $category) {
                foreach ($category['articles'] as $mini) {
                    if ($mini['ref_id'] === $ref) {
                        $key = $category['slug']['en'];
                        $copies[$key] = isset($copies[$key]) ? '#duplicate' : $mini['title']['en'];
                    }
                }
            }
        }
        ksort($copies);

        return [
            'exists' => $article !== null,
            'title' => $article['title']['en'] ?? null,
            'slug' => $article['slug']['en'] ?? null,
            'categories' => array_map(fn (array $mini) => $mini['slug']['en'], $article['categories'] ?? []),
            'copies' => $copies,
        ];
    }

    public function integrity(): array
    {
        $database = $this->database();
        $problems = [];
        $categories = [];
        foreach ($database->selectCollection('categories')->find([], self::TYPEMAP) as $category) {
            $categories[(string) $category['_id']] = $category;
        }
        $articles = [];
        foreach ($database->selectCollection('articles')->find([], self::TYPEMAP) as $article) {
            $articles[(string) $article['_id']] = $article;
        }

        foreach ($articles as $id => $article) {
            foreach ($article['categories'] as $mini) {
                $category = $categories[$mini['ref_id']] ?? null;
                if ($category === null) {
                    $problems[] = "article {$article['autoincrement_id']} links a missing category {$mini['ref_id']}";

                    continue;
                }
                if ($mini['name'] !== $category['name'] || $mini['slug'] !== $category['slug'] || $mini['img_path'] !== $category['media_path']) {
                    $problems[] = "article {$article['autoincrement_id']} holds a stale copy of {$category['slug']['en']}";
                }
                $copies = array_filter($category['articles'], fn (array $copy) => $copy['ref_id'] === $id);
                if (count($copies) !== 1) {
                    $problems[] = sprintf('category %s holds %d copies of article %d', $category['slug']['en'], count($copies), $article['autoincrement_id']);
                } elseif (reset($copies)['title'] !== $article['title'] || reset($copies)['slug'] !== $article['slug']) {
                    $problems[] = "category {$category['slug']['en']} holds a stale copy of article {$article['autoincrement_id']}";
                }
            }
        }
        foreach ($categories as $id => $category) {
            foreach ($category['articles'] as $copy) {
                $article = $articles[$copy['ref_id']] ?? null;
                $linked = $article !== null && in_array($id, array_column($article['categories'], 'ref_id'), true);
                if (! $linked) {
                    $problems[] = "category {$category['slug']['en']} holds an orphan copy {$copy['ref_id']}";
                }
            }
        }

        return $problems;
    }

    public function environment(): array
    {
        $database = $this->database();
        $admin = DB::connection($this->connection)->getClient()->selectDatabase('admin');
        $build = $admin->command(['buildInfo' => 1], self::TYPEMAP)->toArray()[0];
        $hello = $admin->command(['hello' => 1], self::TYPEMAP)->toArray()[0];
        try {
            // a standalone server rejects getDefaultRWConcern: the client then sets no write concern
            $writeConcern = $admin->command(['getDefaultRWConcern' => 1], self::TYPEMAP)->toArray()[0]['defaultWriteConcern'] ?? null;
        } catch (\Throwable) {
            $writeConcern = null;
        }
        $stats = $database->command(['dbStats' => 1], self::TYPEMAP)->toArray()[0];

        return [
            'server' => 'MongoDB '.$build['version'],
            'topology' => isset($hello['setName']) ? 'replica set '.$hello['setName'] : 'standalone',
            'write_concern' => $writeConcern ?? 'implicit server default (the client sets no write concern)',
            'read_preference' => 'primary',
            'database' => $this->databaseName,
            'data_size_bytes' => (int) $stats['dataSize'],
            'index_size_bytes' => (int) $stats['indexSize'],
            'indexes' => BlogIndexes::definitions(),
        ];
    }
}
