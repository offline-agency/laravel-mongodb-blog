<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Fixtures;
use App\Benchmark\Runner;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FixturesTest extends TestCase
{
    private function fixtures(int $seed = 42, int $categories = 25, int $links = 4): Fixtures
    {
        return new Fixtures($seed, 300, $categories, $links, 5, 40, ['a.jpg', 'b.jpg', 'c.jpg']);
    }

    /**
     * @return array<string, array{list<int>, string}>
     */
    public static function impossible(): array
    {
        return [
            'more links than categories' => [[300, 2, 3, 5, 40, 5, 10], 'An article cannot link more categories than exist.'],
            'every category linked' => [[300, 3, 3, 5, 40, 5, 10], 'Moving an article needs a category it does not link yet'],
            'empty bulk' => [[300, 6, 2, 5, 40, 0, 10], 'Bulk and batch sizes must be at least 1.'],
            'empty batch' => [[300, 6, 2, 5, 40, 5, 0], 'Bulk and batch sizes must be at least 1.'],
            // 6 runs x (1 + 5) deleted = 36, plus one stable and one mutable article
            'not enough articles' => [[37, 6, 2, 1, 5, 5, 10], 'Not enough articles: 6 runs delete 36 articles (1 + 5 in bulk per run)'],
        ];
    }

    /**
     * @param  list<int>  $arguments  articles, categories, links, warm-up, samples, bulk size, batch size
     */
    #[DataProvider('impossible')]
    public function test_impossible_profiles_are_rejected(array $arguments, string $message): void
    {
        [$articles, $categories, $links, $warmup, $samples, $bulk, $batch] = $arguments;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new Fixtures(42, $articles, $categories, $links, $warmup, $samples, ['a.jpg'], $bulk, $batch);
    }

    public function test_the_smallest_possible_data_set_is_accepted(): void
    {
        $fixtures = new Fixtures(42, 38, 6, 2, 1, 5, ['a.jpg']);

        $this->assertCount(1, $fixtures->pools['stable']);
        $this->assertCount(1, $fixtures->pools['mutable']);
        $this->assertCount(36, $fixtures->pools['doomed']);
        // below 40 articles the date window of the filtered read is the whole range (it used to throw a ValueError)
        $this->assertSame(['from' => '2026-07-24 00:00:00', 'to' => Fixtures::DATES_END, 'page' => 3], $fixtures->workload['read_filtered_page'][0]);
    }

    public function test_the_same_seed_gives_the_same_data_and_workload(): void
    {
        $this->assertEquals($this->fixtures(), $this->fixtures());
        $this->assertSame($this->fixtures()->workload, $this->fixtures()->workload);
        $this->assertNotEquals($this->fixtures()->articles, $this->fixtures(43)->articles);
        // each scale has its own stream: another scale of the same seed is different data
        $this->assertNotEquals($this->fixtures()->articles, $this->fixtures(42, 100)->articles);
        $this->assertSame('a300-c25-l4', $this->fixtures()->name());
        $this->assertSame(45, $this->fixtures()->runs());
    }

    public function test_every_article_links_the_requested_number_of_distinct_categories(): void
    {
        $fixtures = $this->fixtures();
        $slugs = array_column($fixtures->categories, 'slug');

        $this->assertCount(25, array_unique($slugs));
        $this->assertSame(range(1, 300), array_column($fixtures->articles, 'id'));
        foreach ($fixtures->articles as $article) {
            $this->assertCount(4, array_unique($article['categories']));
            $this->assertSame([], array_diff($article['categories'], $slugs));
            $this->assertStringEndsWith('-'.$article['id'], $article['slug']);
            // cut at the length, a trailing space trimmed
            $this->assertContains(strlen($article['content']), [Fixtures::CONTENT_CHARS - 1, Fixtures::CONTENT_CHARS]);
            $this->assertLessThanOrEqual(Fixtures::EXCERPT_CHARS, strlen($article['excerpt']));
            $this->assertContains($article['media_path'], ['a.jpg', 'b.jpg', 'c.jpg']);
        }
        $this->assertCount(300, array_unique(array_column($fixtures->articles, 'slug')));
    }

    public function test_the_pools_split_every_article_once(): void
    {
        $pools = $this->fixtures()->pools;

        $this->assertCount(45 * 6, $pools['doomed']);
        $this->assertSame([], array_intersect($pools['stable'], $pools['mutable']));
        $this->assertSame([], array_intersect($pools['stable'], $pools['doomed']));
        $this->assertSame([], array_intersect($pools['mutable'], $pools['doomed']));
        $all = [...$pools['stable'], ...$pools['mutable'], ...$pools['doomed']];
        sort($all);
        $this->assertSame(range(1, 300), $all);
    }

    public function test_the_workload_has_one_input_per_run_and_respects_the_pools(): void
    {
        $fixtures = $this->fixtures();
        $byId = array_column($fixtures->articles, null, 'id');
        $pools = $fixtures->pools;

        $this->assertSame(Runner::OPERATIONS, array_keys($fixtures->workload));
        foreach ($fixtures->workload as $operation => $inputs) {
            $this->assertCount(45, $inputs, $operation);
        }
        foreach ($fixtures->workload['read_article_detail'] as $slug) {
            $this->assertContains((int) substr($slug, strrpos($slug, '-') + 1), $pools['stable']);
        }
        foreach ($fixtures->workload['read_article_by_id'] as $id) {
            $this->assertContains($id, $pools['stable']);
        }
        foreach ([...array_column($fixtures->workload['rename_article'], 'id'), ...array_merge(...array_column($fixtures->workload['bulk_update_articles'], 'ids'))] as $id) {
            $this->assertContains($id, $pools['mutable']);
        }
        foreach ($fixtures->workload['bulk_update_articles'] as $update) {
            $this->assertCount(5, array_unique($update['ids']));
        }

        // every article is deleted once, alone or in bulk
        $deleted = [...array_column($fixtures->workload['delete_article'], 'id'), ...array_merge(...array_column($fixtures->workload['bulk_delete_articles'], 'ids'))];
        $this->assertSame($pools['doomed'], $deleted);

        // new articles get their number and slug when written; imported ones carry a unique slug
        foreach ($fixtures->workload['create_article'] as $article) {
            $this->assertArrayNotHasKey('id', $article);
            $this->assertArrayNotHasKey('slug', $article);
        }
        $imported = array_merge(...$fixtures->workload['import_articles']);
        $this->assertCount(45 * 10, $imported);
        $this->assertCount(45 * 10, array_unique(array_column($imported, 'slug')));

        // the filtered read asks for page 3 of a window inside the 100 days
        foreach ($fixtures->workload['read_filtered_page'] as $query) {
            $this->assertSame(Fixtures::FILTERED_PAGE, $query['page']);
            $this->assertLessThan($query['to'], $query['from']);
            $this->assertLessThanOrEqual(Fixtures::DATES_END, $query['to']);
        }
        $this->assertNotEmpty($byId);
    }

    public function test_moves_follow_the_categories_each_article_holds_at_that_point(): void
    {
        $fixtures = $this->fixtures(42, 6, 2);
        $linked = array_column(array_map(fn ($a) => ['id' => $a['id'], 'categories' => $a['categories']], $fixtures->articles), 'categories', 'id');

        foreach ($fixtures->workload['reassign_article'] as $move) {
            $this->assertContains($move['from'], $linked[$move['id']]);
            $this->assertNotContains($move['to'], $linked[$move['id']]);
            $linked[$move['id']] = array_map(fn ($slug) => $slug === $move['from'] ? $move['to'] : $slug, $linked[$move['id']]);
        }
        // with 6 categories and 45 moves, some article moves twice: the sequence matters
        $ids = array_column($fixtures->workload['reassign_article'], 'id');
        $this->assertLessThan(count($ids), count(array_unique($ids)));
    }

    public function test_publication_dates_tie_so_the_secondary_sort_matters(): void
    {
        $dates = array_column($this->fixtures()->articles, 'publication_date');

        $this->assertLessThan(count($dates), count(array_unique($dates)));
        foreach ($dates as $date) {
            $this->assertMatchesRegularExpression('/^2026-\d\d-\d\d \d\d:(00|30):00$/', $date);
        }
    }
}
