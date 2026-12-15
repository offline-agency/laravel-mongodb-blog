<?php

namespace App\Benchmark\Adapters;

use App\Benchmark\Fixtures;
use App\Benchmark\MongoCommandCounter;
use App\Benchmark\Targets;
use App\Services\ArticleWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Database;
use MongoDB\Laravel\Connection;
use MongoDB\Laravel\Query\Builder;
use MongoDB\Operation\FindOneAndUpdate;

/**
 * MongoDB with the official Laravel integration (mongodb/laravel-mongodb query builder) and no
 * denormalisation: an article references its categories by id (category_ids, in the user's order),
 * categories hold no copies. Reads resolve the references with a second query, as the SQL schema
 * joins its pivot; writes touch one document. The database cost of MongoDB without the package.
 */
final class PlainMongoAdapter implements Adapter
{
    private const TYPEMAP = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];

    /** @var array<int, string> article number => _id */
    private array $articleIds = [];

    /** @var array<string, string> category slug => _id */
    private array $categoryIds = [];

    public function __construct(private readonly string $connection, private readonly string $databaseName) {}

    public function name(): string
    {
        return 'mongodb_referenced';
    }

    public function description(): string
    {
        return 'MongoDB, laravel-mongodb query builder without the package: articles reference categories by id, no copies';
    }

    private function db(): Connection
    {
        /** @var Connection */
        return DB::connection($this->connection);
    }

    private function database(): Database
    {
        return $this->db()->getDatabase();
    }

    private function table(string $collection): Builder
    {
        /** @var Builder */
        return $this->db()->table($collection);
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

    /**
     * @return array<string, list<array{key: array<string, int>, name: string, unique?: bool}>>
     */
    public static function indexes(): array
    {
        return [
            'articles' => [
                ['key' => ['slug.en' => 1], 'name' => 'slug_unique', 'unique' => true],
                ['key' => ['publication_date' => -1, 'autoincrement_id' => -1], 'name' => 'publication_order'],
                ['key' => ['category_ids' => 1, 'publication_date' => -1, 'autoincrement_id' => -1], 'name' => 'category_page'],
                ['key' => ['autoincrement_id' => 1], 'name' => 'number_unique', 'unique' => true],
            ],
            'categories' => [
                ['key' => ['slug.en' => 1], 'name' => 'slug_unique', 'unique' => true],
            ],
            'comments' => [
                ['key' => ['article_id' => 1, 'created_at' => 1], 'name' => 'article_comments'],
            ],
        ];
    }

    public function setUp(Fixtures $fixtures): void
    {
        $database = $this->database();
        Targets::assertConnected($this->databaseName, $database->getDatabaseName());
        $database->drop();
        foreach (self::indexes() as $collection => $indexes) {
            $database->selectCollection($collection)->createIndexes($indexes);
        }

        $now = new UTCDateTime;
        $this->categoryIds = [];
        $this->articleIds = [];
        $categories = [];
        foreach ($fixtures->categories as $category) {
            $id = new ObjectId;
            $this->categoryIds[$category['slug']] = (string) $id;
            $document = MongoAdapter::categoryDocument($id, $category, $now);
            unset($document['articles']);
            $categories[] = $document;
        }
        $database->selectCollection('categories')->insertMany($categories);

        foreach (array_chunk($fixtures->articles, 500) as $chunk) {
            $database->selectCollection('articles')->insertMany(array_map(fn (array $article) => $this->document($article['id'], $article, $now), $chunk));
        }
        $database->selectCollection('counters')->insertOne(['_id' => 'articles', 'seq' => count($fixtures->articles)]);
    }

    /**
     * @param  array<string, mixed>  $article
     * @return array<string, mixed>
     */
    private function document(int $number, array $article, UTCDateTime $now): array
    {
        $id = new ObjectId;
        $this->articleIds[$number] = (string) $id;
        $document = MongoAdapter::articleDocument($id, ['id' => $number] + $article, [], $now);
        unset($document['categories']);

        return $document + ['category_ids' => array_map(fn (string $slug) => new ObjectId($this->categoryIds[$slug]), $article['categories'])];
    }

    // ---- reads ---------------------------------------------------------------------------------

    public function readArticleDetail(string $slug): ?array
    {
        return $this->detail($this->table('articles')->where('slug.en', $slug)->first());
    }

    public function readArticleById(int $id): ?array
    {
        return $this->detail($this->table('articles')->find($this->articleIds[$id]));
    }

    /**
     * @param  array<string, mixed>|object|null  $article
     * @return array<string, mixed>|null
     */
    private function detail(array|object|null $article): ?array
    {
        if ($article === null) {
            return null;
        }
        $article = (array) $article;
        $categories = $this->categories($article['category_ids']);

        return [
            'id' => (int) $article['autoincrement_id'],
            'title' => $article['title']['en'],
            'slug' => $article['slug']['en'],
            'author' => $article['author'],
            'publication_date' => self::date($article['publication_date']),
            'categories' => array_map(fn (ObjectId $id) => [
                'slug' => $categories[(string) $id]['slug']['en'],
                'name' => $categories[(string) $id]['name']['en'],
            ], $article['category_ids']),
        ];
    }

    /**
     * @param  list<ObjectId>  $ids
     * @return array<string, array<string, mixed>> _id => category
     */
    private function categories(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->table('categories')->whereIn('_id', array_values(array_unique($ids, SORT_REGULAR)))
            ->get(['_id', 'name', 'slug'])
            ->mapWithKeys(fn ($category) => [(string) ((array) $category)['id'] => (array) $category])
            ->all();
    }

    private static function date(mixed $date): string
    {
        return CarbonImmutable::instance($date instanceof UTCDateTime ? $date->toDateTime() : $date)->utc()->toDateTimeString();
    }

    public function readCategoryPage(string $slug): array
    {
        $category = $this->table('categories')->where('slug.en', $slug)->first();
        $category = $category === null ? null : (array) $category;
        $rows = $category === null ? [] : $this->table('articles')
            ->where('category_ids', new ObjectId((string) $category['id']))
            ->orderBy('publication_date', 'desc')
            ->orderBy('autoincrement_id', 'desc')
            ->limit(Fixtures::PAGE_SIZE + 1)
            ->get(['autoincrement_id', 'title', 'category_ids'])->map(fn ($row) => (array) $row)->all();

        return [
            'category' => $category['name']['en'] ?? null,
            ...$this->page($rows, false),
        ];
    }

    public function readFilteredPage(array $query): array
    {
        $rows = $this->table('articles')
            ->whereBetween('publication_date', [CarbonImmutable::parse($query['from'], 'UTC'), CarbonImmutable::parse($query['to'], 'UTC')])
            ->orderBy('publication_date', 'desc')
            ->orderBy('autoincrement_id', 'desc')
            ->skip(($query['page'] - 1) * Fixtures::PAGE_SIZE)
            ->limit(Fixtures::PAGE_SIZE + 1)
            ->get(['autoincrement_id', 'title', 'publication_date', 'category_ids'])->map(fn ($row) => (array) $row)->all();

        return $this->page($rows, true);
    }

    public function readArticleList(int $page): array
    {
        $rows = $this->table('articles')
            ->orderBy('publication_date', 'desc')
            ->orderBy('autoincrement_id', 'desc')
            ->skip(($page - 1) * Fixtures::PAGE_SIZE)
            ->limit(Fixtures::PAGE_SIZE + 1)
            ->get(['autoincrement_id', 'title', 'publication_date', 'category_ids'])->map(fn ($row) => (array) $row)->all();

        return $this->page($rows, true);
    }

    /**
     * Two queries: the category, then the articles that reference it.
     */
    public function readCategoryDetail(string $slug): array
    {
        $category = $this->table('categories')->where('slug.en', $slug)->first(['_id', 'name', 'description']);
        if ($category === null) {
            return ['category' => null, 'articles' => []];
        }
        $category = (array) $category;
        $articles = $this->table('articles')
            ->where('category_ids', new ObjectId((string) $category['id']))
            ->orderBy('publication_date', 'desc')
            ->orderBy('autoincrement_id', 'desc')
            ->get(['autoincrement_id', 'title', 'publication_date'])
            ->map(fn ($row) => [
                'id' => (int) ((array) $row)['autoincrement_id'],
                'title' => ((array) $row)['title']['en'],
                'publication_date' => self::date(((array) $row)['publication_date']),
            ])->values()->all();

        return [
            'category' => ['name' => $category['name']['en'], 'description' => $category['description']['en']],
            'articles' => $articles,
        ];
    }

    /**
     * One page of article rows, with their category slugs read in one query.
     *
     * @param  list<array<string, mixed>>  $rows  up to PAGE_SIZE + 1 rows
     * @return array{articles: list<array<string, mixed>>, has_more: bool}
     */
    private function page(array $rows, bool $withDate): array
    {
        $page = array_slice($rows, 0, Fixtures::PAGE_SIZE);
        $categories = $this->categories(array_merge(...array_map(fn (array $row) => $row['category_ids'], $page)));

        return [
            'articles' => array_map(fn (array $row) => [
                'id' => (int) $row['autoincrement_id'],
                'title' => $row['title']['en'],
                ...($withDate ? ['publication_date' => self::date($row['publication_date'])] : []),
                'categories' => array_map(fn (ObjectId $id) => $categories[(string) $id]['slug']['en'], $row['category_ids']),
            ], $page),
            'has_more' => count($rows) > Fixtures::PAGE_SIZE,
        ];
    }

    // ---- writes --------------------------------------------------------------------------------

    private function nextNumbers(int $count): int
    {
        $counter = $this->database()->selectCollection('counters')->findOneAndUpdate(
            ['_id' => 'articles'],
            ['$inc' => ['seq' => $count]],
            ['returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER] + self::TYPEMAP,
        );

        return (int) $counter['seq'] - $count + 1;
    }

    public function createArticle(array $article): void
    {
        $number = $this->nextNumbers(1);
        $this->table('articles')->insert($this->document($number, ['slug' => ArticleWriter::slug($article['title'], $number)] + $article, new UTCDateTime));
    }

    public function importArticles(array $articles): void
    {
        $first = $this->nextNumbers(count($articles));
        $now = new UTCDateTime;
        $this->table('articles')->insert(array_map(fn (array $article, int $k) => $this->document($first + $k, $article, $now), array_values($articles), array_keys(array_values($articles))));
    }

    public function renameArticle(array $rename): void
    {
        $this->table('articles')->where('_id', $this->articleIds[$rename['id']])->update(['title.en' => $rename['title'], 'slug.en' => $rename['slug']]);
    }

    public function prepareReassign(array $move, array $current): mixed
    {
        return null;
    }

    public function reassignArticle(array $move, mixed $prepared): void
    {
        // replace the reference in place: the order of the categories is kept
        $this->table('articles')
            ->where('_id', $this->articleIds[$move['id']])
            ->where('category_ids', new ObjectId($this->categoryIds[$move['from']]))
            ->update(['$set' => ['category_ids.$' => new ObjectId($this->categoryIds[$move['to']])]]);
    }

    public function bulkUpdateArticles(array $update): void
    {
        $this->table('articles')
            ->whereIn('_id', array_map(fn (int $id) => $this->articleIds[$id], $update['ids']))
            ->update(['publication_date' => CarbonImmutable::parse($update['publication_date'], 'UTC')]);
    }

    public function renameCategory(array $rename): void
    {
        $this->table('categories')->where('_id', $this->categoryIds[$rename['slug']])->update(['name.en' => $rename['name'], 'description.en' => $rename['description']]);
    }

    public function deleteArticle(array $delete): void
    {
        $ref = $this->articleIds[$delete['id']];
        $this->table('articles')->where('_id', $ref)->delete();
        $this->table('comments')->where('article_id', $ref)->delete();
    }

    public function bulkDeleteArticles(array $delete): void
    {
        $refs = array_map(fn (int $id) => $this->articleIds[$id], $delete['ids']);
        $this->table('articles')->whereIn('_id', $refs)->delete();
        $this->table('comments')->whereIn('article_id', $refs)->delete();
    }

    // ---- verification (never timed) ------------------------------------------------------------

    public function state(int $id): array
    {
        $article = $this->database()->selectCollection('articles')->findOne(['autoincrement_id' => $id], self::TYPEMAP);
        $categories = $article === null ? [] : $this->categories($article['category_ids']);
        $slugs = $article === null ? [] : array_map(fn (ObjectId $ref) => $categories[(string) $ref]['slug']['en'] ?? '#missing', $article['category_ids']);
        $copies = $article === null ? [] : array_fill_keys($slugs, $article['title']['en']);
        ksort($copies);

        return [
            'exists' => $article !== null,
            'title' => $article['title']['en'] ?? null,
            'slug' => $article['slug']['en'] ?? null,
            'publication_date' => $article === null ? null : self::date($article['publication_date']),
            'categories' => $slugs,
            'copies' => $copies,
        ];
    }

    public function categoryState(string $slug): array
    {
        $category = $this->database()->selectCollection('categories')->findOne(['slug.en' => $slug], self::TYPEMAP);

        // nothing is copied: a reference cannot be stale
        return ['name' => $category['name']['en'] ?? null, 'stale_copies' => 0];
    }

    public function integrity(): array
    {
        $database = $this->database();
        $known = array_map('strval', $database->selectCollection('categories')->distinct('_id'));
        $missing = $database->selectCollection('articles')->countDocuments(['category_ids' => ['$elemMatch' => ['$nin' => array_map(fn (string $id) => new ObjectId($id), $known)]]]);

        return $missing === 0 ? [] : ["$missing articles reference a missing category"];
    }

    public function explain(string $operation, mixed $input): array
    {
        $order = ['publication_date' => -1, 'autoincrement_id' => -1];
        [$filter, $options] = match ($operation) {
            'read_article_detail' => [['slug.en' => $input], ['limit' => 1]],
            'read_article_by_id' => [['_id' => new ObjectId($this->articleIds[$input])], ['limit' => 1]],
            'read_category_page' => [['category_ids' => new ObjectId($this->categoryIds[$input])], ['sort' => $order, 'limit' => Fixtures::PAGE_SIZE + 1]],
            'read_filtered_page' => [['publication_date' => [
                '$gte' => new UTCDateTime(CarbonImmutable::parse($input['from'], 'UTC')),
                '$lte' => new UTCDateTime(CarbonImmutable::parse($input['to'], 'UTC')),
            ]], ['sort' => $order, 'skip' => ($input['page'] - 1) * Fixtures::PAGE_SIZE, 'limit' => Fixtures::PAGE_SIZE + 1]],
            'read_article_list' => [[], ['sort' => $order, 'skip' => ($input - 1) * Fixtures::PAGE_SIZE, 'limit' => Fixtures::PAGE_SIZE + 1]],
            // the second query, the one that grows with the category
            'read_category_detail' => [['category_ids' => new ObjectId($this->categoryIds[$input])], ['sort' => $order]],
        };

        return MongoExplain::run($this->database(), 'articles', $filter, $options);
    }

    public function storage(): array
    {
        $stats = $this->database()->command(['dbStats' => 1], self::TYPEMAP)->toArray()[0];

        return ['data_bytes' => (int) $stats['dataSize'], 'index_bytes' => (int) $stats['indexSize']];
    }

    public function environment(): array
    {
        $admin = $this->db()->getClient()->selectDatabase('admin');
        $build = $admin->command(['buildInfo' => 1], self::TYPEMAP)->toArray()[0];
        $hello = $admin->command(['hello' => 1], self::TYPEMAP)->toArray()[0];
        try {
            $writeConcern = $admin->command(['getDefaultRWConcern' => 1], self::TYPEMAP)->toArray()[0]['defaultWriteConcern'] ?? null;
        } catch (\Throwable) {
            $writeConcern = null;
        }

        return [
            'server' => 'MongoDB '.$build['version'],
            'topology' => isset($hello['setName']) ? 'replica set '.$hello['setName'] : 'standalone',
            'write_concern' => $writeConcern ?? 'not reported (getDefaultRWConcern unavailable)',
            'client_write_concern' => ($clientConcern = $this->db()->getClient()->getWriteConcern())->isDefault() ? 'none set' : array_filter(['w' => $clientConcern->getW(), 'j' => $clientConcern->getJournal()], fn ($v) => $v !== null),
            'database' => $this->databaseName,
            'indexes' => self::indexes(),
        ];
    }
}
