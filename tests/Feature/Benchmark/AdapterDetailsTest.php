<?php

namespace Tests\Feature\Benchmark;

use App\Benchmark\Adapters\MongoExplain;
use App\Benchmark\Adapters\MySqlAdapter;
use App\Benchmark\Adapters\PlainMongoAdapter;
use App\Benchmark\Fixtures;
use App\Benchmark\MongoCommandCounter;
use App\Benchmark\Runner;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use Tests\TestCase;

/**
 * What the report records besides the timings (query plans, sizes, durability, command counts), and the
 * edge cases the benchmark workload never produces (missing rows, empty pages, broken references).
 */
class AdapterDetailsTest extends TestCase
{
    private Fixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        // the ci profile's size: on a much smaller table MySQL prefers a full scan for the date window
        $this->fixtures = new Fixtures(42, 120, 6, 2, 1, 5, ['dog.jpeg'], 3, 3);
        config([
            'database.connections.benchmark_mongodb_plain.host' => config('benchmark.mongodb.host'),
            'database.connections.benchmark_mongodb_plain.port' => config('benchmark.mongodb.port'),
            'database.connections.benchmark_mongodb_plain.database' => config('benchmark.mongodb.plain_database'),
            'database.connections.benchmark_mysql.database' => config('benchmark.mysql.database'),
        ]);
        DB::purge('benchmark_mongodb_plain');
        DB::purge('benchmark_mysql');
    }

    private function mysql(): MySqlAdapter
    {
        $adapter = new MySqlAdapter((string) config('benchmark.mysql.database'));
        $adapter->setUp($this->fixtures);

        return $adapter;
    }

    private function plain(): PlainMongoAdapter
    {
        $adapter = new PlainMongoAdapter('benchmark_mongodb_plain', (string) config('benchmark.mongodb.plain_database'));
        $adapter->setUp($this->fixtures);

        return $adapter;
    }

    /** An empty date window: nothing was published in 2001. */
    private const NOTHING_PUBLISHED = ['from' => '2001-01-01 00:00:00', 'to' => '2001-01-02 00:00:00', 'page' => 1];

    public function test_mysql_reads_use_an_index_and_the_report_gets_sizes_and_durability(): void
    {
        $adapter = $this->mysql();

        foreach (Runner::READS as $operation) {
            $plan = $adapter->explain($operation, $this->fixtures->workload[$operation][0]);
            $this->assertFalse($plan['full_scan'], $operation);
            $this->assertNotEmpty($plan['indexes'], $operation);
            $this->assertGreaterThan(0, $plan['examined'], $operation);
            $this->assertNull($plan['returned']);
        }
        $this->assertSame(['PRIMARY'], $adapter->explain('read_article_by_id', 7)['indexes']);

        $size = $adapter->storage();
        $this->assertGreaterThan(0, $size['data_bytes']);
        $this->assertGreaterThan(0, $size['index_bytes']);

        $environment = $adapter->environment();
        $this->assertMatchesRegularExpression('/^MySQL 8\.4\.\d+$/', $environment['server']);
        $this->assertSame('InnoDB', $environment['engine']);
        $this->assertSame(['innodb_flush_log_at_trx_commit', 'sync_binlog', 'log_bin'], array_keys($environment['durability']));
        $this->assertNotNull($environment['durability']['innodb_flush_log_at_trx_commit']);
        $this->assertNotNull($environment['transaction_isolation']);
        $this->assertGreaterThan(0, $environment['innodb_buffer_pool_size']);
        $this->assertSame('blog_bench', $environment['database']);
    }

    public function test_mysql_counts_statements_and_transactions_of_one_call_only(): void
    {
        $adapter = $this->mysql();

        $adapter->startCounting();
        $adapter->createArticle($this->fixtures->workload['create_article'][0]);
        $this->assertSame(['total' => 5, 'by_command' => ['begin' => 1, 'commit' => 1, 'insert' => 2, 'update' => 1]], $adapter->takeCounts());

        // not counting outside the timed call
        $adapter->readArticleById(1);
        $adapter->startCounting();
        $this->assertSame(['total' => 0, 'by_command' => []], $adapter->takeCounts());

        $adapter->startCounting();
        $adapter->readArticleDetail($this->fixtures->articles[0]['slug']);
        $this->assertSame(['total' => 2, 'by_command' => ['select' => 2]], $adapter->takeCounts());

        // set up again (the next scale): the listeners are not registered twice
        $adapter->setUp($this->fixtures);
        $adapter->startCounting();
        $adapter->createArticle($this->fixtures->workload['create_article'][1]);
        $this->assertSame(5, $adapter->takeCounts()['total']);
    }

    public function test_mysql_edge_cases_and_a_dangling_pivot_row(): void
    {
        $adapter = $this->mysql();

        $this->assertNull($adapter->readArticleDetail('no-such-article'));
        $this->assertNull($adapter->readArticleById(999_999));
        $this->assertSame(['category' => null, 'articles' => [], 'has_more' => false], $adapter->readCategoryPage('no-such-category'));
        $this->assertSame(['category' => null, 'articles' => []], $adapter->readCategoryDetail('no-such-category'));
        $this->assertSame(['articles' => [], 'has_more' => false], $adapter->readFilteredPage(self::NOTHING_PUBLISHED));
        $this->assertSame(['exists' => false, 'title' => null, 'slug' => null, 'publication_date' => null, 'categories' => [], 'copies' => []], $adapter->state(999_999));
        $this->assertSame(['name' => null, 'stale_copies' => 0], $adapter->categoryState('no-such-category'));
        $this->assertSame([], $adapter->integrity());
        $this->assertNull($adapter->prepareReassign(['id' => 1, 'from' => 'a', 'to' => 'b'], []));
        $this->assertNull($adapter->settle(microtime(true)));

        $db = DB::connection('benchmark_mysql');
        $db->statement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $db->table('article_category')->insert(['article_id' => 999_999, 'category_id' => 1, 'position' => 0]);
        } finally {
            $db->statement('SET FOREIGN_KEY_CHECKS = 1');
        }
        $this->assertSame(['1 pivot rows point at a missing row'], $adapter->integrity());
    }

    public function test_mysql_refuses_to_reset_a_database_it_was_not_given(): void
    {
        $adapter = new MySqlAdapter('blog_bench_other');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Refusing to reset "blog_bench": the benchmark expected "blog_bench_other".');
        $adapter->setUp($this->fixtures);
    }

    public function test_mongodb_without_copies_reports_plans_sizes_and_durability(): void
    {
        $adapter = $this->plain();

        foreach (Runner::READS as $operation) {
            $plan = $adapter->explain($operation, $this->fixtures->workload[$operation][0]);
            $this->assertFalse($plan['full_scan'], $operation);
            $this->assertNotEmpty($plan['indexes'], $operation);
        }
        $this->assertSame(['category_page'], $adapter->explain('read_category_page', $this->fixtures->categories[0]['slug'])['indexes']);
        $this->assertGreaterThan(0, $adapter->storage()['data_bytes']);

        $environment = $adapter->environment();
        $this->assertMatchesRegularExpression('/^MongoDB 8\.0\.\d+$/', $environment['server']);
        $this->assertContains($environment['topology'], ['standalone', 'replica set rs0'], (string) $environment['topology']);
        $this->assertArrayHasKey('write_concern', $environment);
        $this->assertSame('none set', $environment['client_write_concern']);
        $this->assertSame('blog_bench_plain', $environment['database']);
        $this->assertSame(PlainMongoAdapter::indexes(), $environment['indexes']);
        $this->assertSame('mongodb_referenced', $adapter->name());
        $this->assertStringContainsString('no copies', $adapter->description());
    }

    public function test_mongodb_without_copies_counts_commands_and_handles_edge_cases(): void
    {
        MongoCommandCounter::instance();
        $adapter = $this->plain();

        $adapter->startCounting();
        $adapter->readArticleDetail($this->fixtures->articles[0]['slug']);
        // the article, then its categories
        $this->assertSame(['total' => 2, 'by_command' => ['find' => 2]], $adapter->takeCounts());

        $this->assertNull($adapter->readArticleDetail('no-such-article'));
        $this->assertSame(['category' => null, 'articles' => [], 'has_more' => false], $adapter->readCategoryPage('no-such-category'));
        $this->assertSame(['category' => null, 'articles' => []], $adapter->readCategoryDetail('no-such-category'));
        $this->assertSame(['articles' => [], 'has_more' => false], $adapter->readFilteredPage(self::NOTHING_PUBLISHED));
        $this->assertFalse($adapter->state(999_999)['exists']);
        $this->assertSame(['name' => null, 'stale_copies' => 0], $adapter->categoryState('no-such-category'));
        $this->assertNull($adapter->prepareReassign(['id' => 1, 'from' => 'a', 'to' => 'b'], []));
        $this->assertNull($adapter->settle(microtime(true)));
        $this->assertSame([], $adapter->integrity());

        // a reference to a category that no longer exists
        DB::connection('benchmark_mongodb_plain')->getDatabase()->selectCollection('articles')
            ->updateOne(['autoincrement_id' => 1], ['$push' => ['category_ids' => new ObjectId]]);
        $this->assertSame(['1 articles reference a missing category'], $adapter->integrity());
        $this->assertContains('#missing', $adapter->state(1)['categories']);
    }

    public function test_explain_tells_an_index_scan_from_a_collection_scan(): void
    {
        $database = DB::connection('mongodb')->getClient()->selectDatabase('blog_bench_explain');
        try {
            $collection = $database->selectCollection('items');
            $collection->insertMany(array_map(fn (int $i) => ['n' => $i, 'm' => $i % 7], range(1, 50)));
            $collection->createIndex(['n' => 1], ['name' => 'by_n']);

            $this->assertSame(['indexes' => ['by_n'], 'full_scan' => false, 'examined' => 1, 'returned' => 1], MongoExplain::run($database, 'items', ['n' => 5], ['limit' => 1]));
            $scan = MongoExplain::run($database, 'items', ['m' => 3], []);
            $this->assertSame([], $scan['indexes']);
            $this->assertTrue($scan['full_scan']);
            $this->assertSame(50, $scan['examined']);
            $this->assertSame(7, $scan['returned']);
        } finally {
            $database->drop();
        }
    }
}
