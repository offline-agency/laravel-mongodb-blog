<?php

namespace Tests\Feature\Benchmark;

use App\Benchmark\Adapters\AutoSyncAdapter;
use App\Benchmark\Adapters\MySqlAdapter;
use App\Benchmark\Fixtures;
use App\Services\ArticleWriter;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use Tests\TestCase;

/**
 * The benchmark's integrity check must catch every kind of broken link, or a run could pass on corrupt data.
 * Runs against the benchmark databases, configured as blog:benchmark configures them.
 */
class AdapterIntegrityTest extends TestCase
{
    private function useBenchmarkDatabases(): void
    {
        config([
            'database.connections.mongodb.host' => config('benchmark.mongodb.host'),
            'database.connections.mongodb.port' => config('benchmark.mongodb.port'),
            'database.connections.mongodb.dsn' => null,
            'database.connections.mongodb.database' => config('benchmark.mongodb.autosync_database'),
            'database.connections.benchmark_mysql.database' => config('benchmark.mysql.database'),
            'laravel-mongo-auto-sync.use_background_sync' => false,
        ]);
        DB::purge('mongodb');
        DB::purge('benchmark_mysql');
    }

    private function fixtures(): Fixtures
    {
        return new Fixtures(42, 60, 6, 2, 1, 5, ['dog.jpeg']);
    }

    public function test_a_consistent_database_has_no_problem_and_a_missing_slug_reads_nothing(): void
    {
        $this->useBenchmarkDatabases();
        $mongo = new AutoSyncAdapter(config('benchmark.mongodb.autosync_database'), app(ArticleWriter::class));
        $mysql = new MySqlAdapter(config('benchmark.mysql.database'));
        $mongo->setUp($this->fixtures());
        $mysql->setUp($this->fixtures());

        $this->assertSame([], $mongo->integrity());
        $this->assertSame([], $mysql->integrity());
        $this->assertNull($mongo->readArticleDetail('no-such-article'));
        $this->assertNull($mysql->readArticleDetail('no-such-article'));
        $this->assertSame(['category' => null, 'articles' => []], $mongo->readCategoryDetail('no-such-category'));
    }

    public function test_every_kind_of_broken_link_is_reported(): void
    {
        $this->useBenchmarkDatabases();
        $adapter = new AutoSyncAdapter(config('benchmark.mongodb.autosync_database'), app(ArticleWriter::class));
        $adapter->setUp($this->fixtures());
        $database = DB::connection('mongodb')->getDatabase();
        $typeMap = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];
        $articles = $database->selectCollection('articles');
        $categories = $database->selectCollection('categories');

        $first = $articles->findOne(['autoincrement_id' => 1], $typeMap);
        $second = $articles->findOne(['autoincrement_id' => 2], $typeMap);
        $third = $articles->findOne(['autoincrement_id' => 3], $typeMap);
        [$a, $b] = $first['categories'];

        // 1: a stale category copy in the article, and the category's copy of the article removed
        $articles->updateOne(['_id' => $first['_id']], ['$set' => ['categories.0.name' => ['en' => 'Old name']]]);
        $categories->updateOne(['_id' => new ObjectId($b['ref_id'])], ['$pull' => ['articles' => ['ref_id' => (string) $first['_id']]]]);
        // 2: a link to a category that does not exist, and a stale article copy in a category
        $articles->updateOne(['_id' => $second['_id']], ['$push' => ['categories' => ['ref_id' => (string) new ObjectId, 'name' => ['en' => 'x'], 'slug' => ['en' => 'x'], 'img_path' => null]]]);
        $categories->updateOne(
            ['_id' => new ObjectId($second['categories'][0]['ref_id']), 'articles.ref_id' => (string) $second['_id']],
            ['$set' => ['articles.$.title' => ['en' => 'Old title']]],
        );
        // 3: a copy in a category the article does not link to
        $unlinked = $categories->findOne(['_id' => ['$nin' => array_map(fn ($mini) => new ObjectId($mini['ref_id']), $third['categories'])]], $typeMap);
        $categories->updateOne(['_id' => $unlinked['_id']], ['$push' => ['articles' => ['ref_id' => (string) $third['_id'], 'title' => $third['title'], 'slug' => $third['slug']]]]);

        $problems = implode("\n", $adapter->integrity());

        $this->assertStringContainsString('article 1 holds a stale copy of', $problems);
        $this->assertMatchesRegularExpression('/category \S+ holds 0 copies of article 1/', $problems);
        $this->assertStringContainsString('article 2 links a missing category', $problems);
        $this->assertMatchesRegularExpression('/category \S+ holds a stale copy of article 2/', $problems);
        $this->assertMatchesRegularExpression('/category \S+ holds an orphan copy '.$third['_id'].'/', $problems);
    }
}
