<?php

namespace App\Benchmark;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The logical data set and the workload of one scale, generated once from a seed.
 *
 * Articles are identified by their number (autoincrement_id / the SQL primary key), categories
 * by their slug. Every adapter receives exactly these values.
 */
final class Fixtures
{
    private const WORDS = [
        'mongo', 'laravel', 'document', 'embedded', 'reference', 'category', 'article', 'index', 'replica', 'shard',
        'query', 'cursor', 'driver', 'schema', 'pivot', 'table', 'join', 'cache', 'queue', 'worker',
        'travel', 'food', 'music', 'design', 'science', 'sport', 'garden', 'history', 'ocean', 'mountain',
        'river', 'city', 'night', 'window', 'bridge', 'street', 'canvas', 'pixel', 'signal', 'harbour',
    ];

    public const CONTENT_CHARS = 2000;

    public const EXCERPT_CHARS = 200;

    public const DESCRIPTION_CHARS = 120;

    /** @var list<array{slug: string, name: string, description: string, media_path: string}> */
    public readonly array $categories;

    /** @var list<array{id: int, title: string, slug: string, excerpt: string, content: string, author: string, media_path: string, publication_date: string, categories: list<string>}> */
    public readonly array $articles;

    /** @var array<string, list<mixed>> operation => warm-up inputs followed by sample inputs */
    public readonly array $workload;

    private Randomizer $random;

    /**
     * @param  list<string>  $images
     */
    public function __construct(
        public readonly int $seed,
        public readonly int $articleCount,
        public readonly int $categoryCount,
        public readonly int $links,
        public readonly int $warmup,
        public readonly int $samples,
        private readonly array $images,
    ) {
        if ($links > $categoryCount) {
            throw new \InvalidArgumentException('An article cannot link more categories than exist.');
        }
        if (3 * ($warmup + $samples) > $articleCount) {
            throw new \InvalidArgumentException('Not enough articles for disjoint rename, reassign and delete targets.');
        }

        // one stream per scale: the same seed gives the same data whatever ran before
        $this->random = new Randomizer(new Mt19937($seed * 1_000_003 + $categoryCount * 101 + $links));

        $this->categories = $this->makeCategories();
        $this->articles = array_map(fn (int $id) => $this->makeArticle($id), range(1, $articleCount));
        $this->workload = $this->makeWorkload();
    }

    public function name(): string
    {
        return sprintf('c%d-l%d', $this->categoryCount, $this->links);
    }

    public function runs(): int
    {
        return $this->warmup + $this->samples;
    }

    /**
     * @return list<array{slug: string, name: string, description: string, media_path: string}>
     */
    private function makeCategories(): array
    {
        $categories = [];
        for ($i = 1; $i <= $this->categoryCount; $i++) {
            $name = sprintf('Category %03d %s', $i, ucfirst($this->word()));
            $categories[] = [
                'slug' => Str::slug($name),
                'name' => $name,
                'description' => $this->text(self::DESCRIPTION_CHARS),
                'media_path' => $this->pick($this->images),
            ];
        }

        return $categories;
    }

    /**
     * @return array{id: int, title: string, slug: string, excerpt: string, content: string, author: string, media_path: string, publication_date: string, categories: list<string>}
     */
    private function makeArticle(int $id): array
    {
        $title = ucfirst($this->words(5));

        return [
            'id' => $id,
            'title' => $title,
            'slug' => Str::slug($title).'-'.$id,
            'excerpt' => $this->text(self::EXCERPT_CHARS),
            'content' => $this->text(self::CONTENT_CHARS),
            'author' => ucfirst($this->word()).' '.ucfirst($this->word()),
            'media_path' => $this->pick($this->images),
            // minute resolution over 100 days: ties exist and exercise the secondary sort key
            'publication_date' => CarbonImmutable::parse('2026-11-01 00:00:00', 'UTC')
                ->subMinutes($this->random->getInt(0, 100 * 24 * 60 / 30) * 30)
                ->toDateTimeString(),
            'categories' => $this->categorySlugs($this->links),
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function makeWorkload(): array
    {
        $runs = $this->runs();
        $ids = $this->random->shuffleArray(range(1, $this->articleCount));
        $renamed = array_slice($ids, 0, $runs);
        $reassigned = array_slice($ids, $runs, $runs);
        $deleted = array_slice($ids, 2 * $runs, $runs);

        $byId = array_column($this->articles, null, 'id');
        $allSlugs = array_column($this->categories, 'slug');

        $workload = [
            'read_article_detail' => array_map(fn () => $this->articles[$this->random->getInt(0, $this->articleCount - 1)]['slug'], range(1, $runs)),
            'read_category_page' => array_map(fn () => $this->pick($allSlugs), range(1, $runs)),
            'create_article' => array_map(fn (int $i) => $this->makeArticle($this->articleCount + $i), range(1, $runs)),
            'rename_article' => array_map(fn (int $id) => [
                'id' => $id,
                'title' => 'Renamed '.$id.' '.$this->words(3),
            ], $renamed),
            'reassign_article' => array_map(function (int $id) use ($byId, $allSlugs) {
                $current = $byId[$id]['categories'];
                $candidates = array_values(array_diff($allSlugs, $current));

                return ['id' => $id, 'from' => $current[0], 'to' => $this->pick($candidates)];
            }, $reassigned),
            'delete_article' => array_map(fn (int $id) => ['id' => $id], $deleted),
        ];

        foreach ($workload['rename_article'] as &$rename) {
            $rename['slug'] = Str::slug($rename['title']).'-'.$rename['id'];
        }

        return $workload;
    }

    /**
     * @return list<string>
     */
    private function categorySlugs(int $count): array
    {
        $slugs = array_column($this->categories, 'slug');
        $picked = [];
        while (count($picked) < $count) {
            $slug = $this->pick($slugs);
            if (! in_array($slug, $picked, true)) {
                $picked[] = $slug;
            }
        }

        return $picked;
    }

    private function word(): string
    {
        return self::WORDS[$this->random->getInt(0, count(self::WORDS) - 1)];
    }

    private function words(int $count): string
    {
        return implode(' ', array_map(fn () => $this->word(), range(1, $count)));
    }

    private function text(int $length): string
    {
        $text = '';
        while (strlen($text) < $length) {
            $text .= ucfirst($this->words($this->random->getInt(6, 12))).'. ';
        }

        return rtrim(substr($text, 0, $length));
    }

    /**
     * @template T
     *
     * @param  list<T>  $values
     * @return T
     */
    private function pick(array $values): mixed
    {
        return $values[$this->random->getInt(0, count($values) - 1)];
    }
}
