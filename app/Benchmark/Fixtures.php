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
 *
 * The articles are split into three disjoint pools, so the operations can run in any order:
 * - stable: only read (detail and primary-key reads always find the slug and number they ask for);
 * - mutable: renamed, moved and rescheduled, possibly several times (the runner tracks the state);
 * - doomed: deleted once each, alone or in bulk.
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

    /** Publication dates fall on 30-minute steps over 100 days before this instant. */
    public const DATES_END = '2026-11-01 00:00:00';

    public const DATE_STEPS = 100 * 24 * 2;

    /** Page size of the paginated reads; the filtered read asks for page 3. */
    public const PAGE_SIZE = 10;

    public const FILTERED_PAGE = 3;

    /** @var list<array{slug: string, name: string, description: string, media_path: string}> */
    public readonly array $categories;

    /** @var list<array{id: int, title: string, slug: string, excerpt: string, content: string, author: string, media_path: string, publication_date: string, categories: list<string>}> */
    public readonly array $articles;

    /** @var array<string, list<mixed>> operation => warm-up inputs followed by sample inputs */
    public readonly array $workload;

    /** @var array{stable: list<int>, mutable: list<int>, doomed: list<int>} */
    public readonly array $pools;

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
        public readonly int $bulkSize = 5,
        public readonly int $batchSize = 10,
    ) {
        if ($links > $categoryCount) {
            throw new \InvalidArgumentException('An article cannot link more categories than exist.');
        }
        if ($links === $categoryCount) {
            throw new \InvalidArgumentException('Moving an article needs a category it does not link yet: use fewer links than categories.');
        }
        if ($bulkSize < 1 || $batchSize < 1) {
            throw new \InvalidArgumentException('Bulk and batch sizes must be at least 1.');
        }
        if ($this->runs() * (1 + $bulkSize) + 2 > $articleCount) {
            throw new \InvalidArgumentException(sprintf(
                'Not enough articles: %d runs delete %d articles (1 + %d in bulk per run), and the stable and mutable pools need at least one each.',
                $this->runs(), $this->runs() * (1 + $bulkSize), $bulkSize,
            ));
        }

        // one stream per scale: the same seed gives the same data whatever ran before
        $this->random = new Randomizer(new Mt19937($seed * 1_000_003 + $categoryCount * 101 + $links));

        $this->categories = $this->makeCategories();
        $this->articles = array_map(fn (int $id) => $this->makeArticle($id), range(1, $articleCount));
        $this->pools = $this->makePools();
        $this->workload = $this->makeWorkload();
    }

    public function name(): string
    {
        return sprintf('a%d-c%d-l%d', $this->articleCount, $this->categoryCount, $this->links);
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
            $name = sprintf('Category %04d %s', $i, ucfirst($this->word()));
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
            // ties exist and exercise the secondary sort key
            'publication_date' => $this->date($this->random->getInt(0, self::DATE_STEPS)),
            'categories' => $this->categorySlugs($this->links),
        ];
    }

    private function date(int $step): string
    {
        return CarbonImmutable::parse(self::DATES_END, 'UTC')->subMinutes($step * 30)->toDateTimeString();
    }

    /**
     * @return array{stable: list<int>, mutable: list<int>, doomed: list<int>}
     */
    private function makePools(): array
    {
        $ids = $this->random->shuffleArray(range(1, $this->articleCount));
        $doomed = array_slice($ids, 0, $this->runs() * (1 + $this->bulkSize));
        $rest = array_slice($ids, count($doomed));
        $half = intdiv(count($rest), 2);

        return ['stable' => array_slice($rest, 0, $half), 'mutable' => array_slice($rest, $half), 'doomed' => $doomed];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function makeWorkload(): array
    {
        $runs = range(1, $this->runs());
        $byId = array_column($this->articles, null, 'id');
        $allSlugs = array_column($this->categories, 'slug');
        $stable = $this->pools['stable'];
        $mutable = $this->pools['mutable'];
        $doomed = $this->pools['doomed'];

        // the moves are generated in order against the categories each article holds at that point
        $linked = array_map(fn (array $article) => $article['categories'], array_intersect_key($byId, array_flip($mutable)));
        // enough articles for page 3 of a date window on average: about 4 pages of matches (the whole range below 40 articles)
        $windowSteps = min(self::DATE_STEPS, max(1, (int) ceil(4 * self::PAGE_SIZE * self::DATE_STEPS / $this->articleCount)));

        $workload = [
            'read_article_detail' => array_map(fn () => $byId[$this->pick($stable)]['slug'], $runs),
            'read_article_by_id' => array_map(fn () => $this->pick($stable), $runs),
            'read_category_page' => array_map(fn () => $this->pick($allSlugs), $runs),
            'read_filtered_page' => array_map(function () use ($windowSteps) {
                $end = $this->random->getInt($windowSteps, self::DATE_STEPS);

                return ['from' => $this->date($end), 'to' => $this->date($end - $windowSteps), 'page' => self::FILTERED_PAGE];
            }, $runs),
            'read_article_list' => array_map(fn () => 1, $runs),
            'read_category_detail' => array_map(fn () => $this->pick($allSlugs), $runs),
            'create_article' => array_map(fn () => self::withoutId($this->makeArticle(0)), $runs),
            'import_articles' => array_map(fn (int $run) => array_map(function (int $k) use ($run) {
                $article = self::withoutId($this->makeArticle(0));
                $article['slug'] = Str::slug($article['title']).'-import-'.$run.'-'.$k;

                return $article;
            }, range(1, $this->batchSize)), $runs),
            'rename_article' => array_map(function () use ($mutable) {
                $id = $this->pick($mutable);
                $title = 'Renamed '.$id.' '.$this->words(3);

                return ['id' => $id, 'title' => $title, 'slug' => Str::slug($title).'-'.$id];
            }, $runs),
            'reassign_article' => array_map(function () use ($mutable, $allSlugs, &$linked) {
                $id = $this->pick($mutable);
                $from = $this->pick($linked[$id]);
                $to = $this->pick(array_values(array_diff($allSlugs, $linked[$id])));
                $linked[$id] = array_map(fn (string $slug) => $slug === $from ? $to : $slug, $linked[$id]);

                return ['id' => $id, 'from' => $from, 'to' => $to];
            }, $runs),
            'bulk_update_articles' => array_map(fn () => [
                'ids' => $this->distinct($mutable, $this->bulkSize),
                'publication_date' => $this->date($this->random->getInt(0, self::DATE_STEPS)),
            ], $runs),
            'rename_category' => array_map(function (int $run) use ($allSlugs) {
                $slug = $this->pick($allSlugs);

                return ['slug' => $slug, 'name' => 'Renamed '.$run.' '.ucfirst($this->words(2)), 'description' => $this->text(self::DESCRIPTION_CHARS)];
            }, $runs),
            'delete_article' => array_map(fn (int $run) => ['id' => $doomed[$run - 1]], $runs),
            'bulk_delete_articles' => array_map(fn (int $run) => [
                'ids' => array_slice($doomed, $this->runs() + ($run - 1) * $this->bulkSize, $this->bulkSize),
            ], $runs),
        ];

        return $workload;
    }

    /**
     * @param  array<string, mixed>  $article
     * @return array<string, mixed>
     */
    private static function withoutId(array $article): array
    {
        // the number, and the slug built from it, are assigned when the article is written
        unset($article['id'], $article['slug']);

        return $article;
    }

    /**
     * @param  list<int>  $values
     * @return list<int>
     */
    private function distinct(array $values, int $count): array
    {
        return array_slice($this->random->shuffleArray($values), 0, min($count, count($values)));
    }

    /**
     * @return list<string>
     */
    private function categorySlugs(int $count): array
    {
        return $this->distinctStrings(array_column($this->categories, 'slug'), $count);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function distinctStrings(array $values, int $count): array
    {
        $picked = [];
        while (count($picked) < $count) {
            $value = $this->pick($values);
            if (! in_array($value, $picked, true)) {
                $picked[] = $value;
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
