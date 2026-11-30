<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Fixtures;
use PHPUnit\Framework\TestCase;

class FixturesTest extends TestCase
{
    private function fixtures(int $seed = 42, int $categories = 25, int $links = 4): Fixtures
    {
        return new Fixtures($seed, 300, $categories, $links, 5, 40, ['a.jpg', 'b.jpg', 'c.jpg']);
    }

    public function test_impossible_profiles_are_rejected(): void
    {
        try {
            new Fixtures(42, 300, 2, 3, 5, 40, ['a.jpg']);
            $this->fail('more links than categories');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('An article cannot link more categories than exist.', $exception->getMessage());
        }

        $this->expectExceptionMessage('Not enough articles for disjoint rename, reassign and delete targets.');
        new Fixtures(42, 10, 6, 2, 1, 5, ['a.jpg']);
    }

    public function test_the_same_seed_gives_the_same_data_and_workload(): void
    {
        $this->assertEquals($this->fixtures(), $this->fixtures());
        $this->assertNotEquals($this->fixtures()->articles, $this->fixtures(43)->articles);
    }

    public function test_every_article_links_the_requested_number_of_distinct_categories(): void
    {
        $fixtures = $this->fixtures();
        $slugs = array_column($fixtures->categories, 'slug');

        $this->assertCount(25, array_unique($slugs));
        foreach ($fixtures->articles as $article) {
            $this->assertCount(4, array_unique($article['categories']));
            $this->assertSame([], array_diff($article['categories'], $slugs));
            $this->assertStringEndsWith('-'.$article['id'], $article['slug']);
        }
    }

    public function test_the_write_workload_uses_disjoint_articles(): void
    {
        $fixtures = $this->fixtures();
        $renamed = array_column($fixtures->workload['rename_article'], 'id');
        $moved = array_column($fixtures->workload['reassign_article'], 'id');
        $deleted = array_column($fixtures->workload['delete_article'], 'id');

        $this->assertCount(45, array_unique([...$renamed]));
        $this->assertSame([], array_intersect($renamed, $moved));
        $this->assertSame([], array_intersect($renamed, $deleted));
        $this->assertSame([], array_intersect($moved, $deleted));

        $byId = array_column($fixtures->articles, null, 'id');
        foreach ($fixtures->workload['reassign_article'] as $move) {
            $this->assertContains($move['from'], $byId[$move['id']]['categories']);
            $this->assertNotContains($move['to'], $byId[$move['id']]['categories']);
        }
        foreach ($fixtures->workload['create_article'] as $i => $article) {
            $this->assertSame(301 + $i, $article['id']);
        }
    }

    public function test_publication_dates_tie_so_the_secondary_sort_matters(): void
    {
        $dates = array_column($this->fixtures()->articles, 'publication_date');

        $this->assertLessThan(count($dates), count(array_unique($dates)));
    }
}
