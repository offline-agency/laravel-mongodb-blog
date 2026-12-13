<?php

namespace App\Benchmark;

/**
 * The SVG chart committed next to each report: one panel per scale, one row per operation, a dot
 * at the p50 of every implementation with a whisker to its p95, on a logarithmic millisecond axis
 * (the values span three orders of magnitude). The queued implementation also gets a hollow marker
 * at its p50 time to consistency. Each implementation has its own colour AND marker shape, the
 * values are in each mark's <title> (hover) and the same numbers are in the CSV and markdown tables.
 */
final class Charts
{
    /** adapter => [light colour, dark colour, shape] (validated categorical palette, fixed order) */
    private const SERIES = [
        'mysql' => ['#257de0', '#338ced', 'circle'],
        'mongodb_referenced' => ['#f47230', '#e76624', 'square'],
        'mongodb_autosync' => ['#00b894', '#00a888', 'diamond'],
        'mongodb_autosync_queue' => ['#f2a600', '#d28e05', 'triangle'],
        'mongodb_manual' => ['#ee7fac', '#e24d8b', 'cross'],
    ];

    public const LABELS = [
        'read_article_detail' => 'Article detail (by slug)',
        'read_article_by_id' => 'Article by primary key',
        'read_category_page' => 'Category page, first 10',
        'read_filtered_page' => 'Date filter, page 3',
        'read_article_list' => 'Article list, first 10',
        'read_category_detail' => 'Category detail, all its articles',
        'create_article' => 'Create article',
        'import_articles' => 'Import a batch',
        'rename_article' => 'Rename article',
        'reassign_article' => 'Move to another category',
        'bulk_update_articles' => 'Bulk reschedule',
        'rename_category' => 'Rename category',
        'delete_article' => 'Delete article',
        'bulk_delete_articles' => 'Bulk delete',
    ];

    private const ROW = 26;

    private const LEFT = 200;

    private const WIDTH = 900;

    /**
     * @param  array<string, mixed>  $report
     */
    public static function latency(array $report): string
    {
        $adapters = array_values(array_filter(array_keys(self::SERIES), fn ($name) => isset($report['adapters'][$name])));
        $values = [];
        foreach ($report['scales'] as $scale) {
            foreach ($scale['operations'] as $results) {
                foreach ($results as $r) {
                    $values[] = $r['p50_ms'];
                    $values[] = $r['p95_ms'];
                    if (isset($r['queued'])) {
                        $values[] = $r['queued']['consistency']['p50_ms'];
                    }
                }
            }
        }
        $min = 10 ** floor(log10(max(0.01, min($values))));
        $max = 10 ** ceil(log10(max($values)));
        $plotWidth = self::WIDTH - self::LEFT - 30;
        $x = fn (float $ms) => self::LEFT + $plotWidth * (log10(max($ms, $min)) - log10($min)) / (log10($max) - log10($min));

        $panelHeight = count(Runner::OPERATIONS) * self::ROW + 70;
        $height = 90 + count($report['scales']) * $panelHeight + 20;
        $svg = [];
        $svg[] = sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%d" height="%d" font-family="system-ui, -apple-system, Segoe UI, sans-serif" font-size="12" role="img" aria-labelledby="t d">', self::WIDTH, $height, self::WIDTH, $height);
        $svg[] = '<title id="t">Latency per operation, p50 with whisker to p95, log scale</title>';
        $svg[] = sprintf('<desc id="d">%s profile, seed %d. Values in the CSV and markdown files next to this chart.</desc>', self::e($report['profile']), $report['seed']);
        $svg[] = '<style>.bg{fill:#fff}.ink{fill:#191919}.ink2{fill:#666}.grid{stroke:#e7e7e7}.axis{stroke:#c2c2c2}';
        foreach ($adapters as $i => $name) {
            $svg[] = sprintf('.s%d{fill:%s;stroke:%s}.h%d{fill:#fff;stroke:%s}', $i, self::SERIES[$name][0], self::SERIES[$name][0], $i, self::SERIES[$name][0]);
        }
        $svg[] = '@media (prefers-color-scheme: dark){.bg{fill:#191919}.ink{fill:#efefef}.ink2{fill:#9c9c9c}.grid{stroke:#303030}.axis{stroke:#474747}';
        foreach ($adapters as $i => $name) {
            $svg[] = sprintf('.s%d{fill:%s;stroke:%s}.h%d{fill:#191919;stroke:%s}', $i, self::SERIES[$name][1], self::SERIES[$name][1], $i, self::SERIES[$name][1]);
        }
        $svg[] = '}</style>';
        $svg[] = sprintf('<rect class="bg" width="%d" height="%d"/>', self::WIDTH, $height);
        $svg[] = sprintf('<text class="ink" x="16" y="26" font-size="15" font-weight="600">Latency per operation (ms, log scale): dot = p50, line = p50 to p95</text>');
        $svg[] = sprintf('<text class="ink2" x="16" y="44">%s profile, seed %d, %s. Hollow triangle: queued AutoSync, p50 time until the worker finished the write.</text>', self::e($report['profile']), $report['seed'], self::e(substr((string) $report['generated_at'], 0, 10)));

        // legend: one row above the panels
        $lx = 16;
        foreach ($adapters as $i => $name) {
            $svg[] = self::marker(self::SERIES[$name][2], $lx + 6, 66, "s$i");
            $svg[] = sprintf('<text class="ink2" x="%d" y="70">%s</text>', $lx + 16, self::e($name));
            $lx += 24 + 7 * strlen($name);
        }

        $top = 90;
        foreach ($report['scales'] as $scale) {
            $svg[] = sprintf(
                '<text class="ink" x="16" y="%d" font-weight="600">%s articles, %s categories, %d link(s) per article: %d samples x %d repetition(s)</text>',
                $top + 14, number_format($scale['articles']), number_format($scale['categories']), $scale['links_per_article'], $scale['samples'], $scale['repetitions'] ?? 1,
            );
            $plotTop = $top + 30;
            $plotBottom = $plotTop + count(Runner::OPERATIONS) * self::ROW;
            for ($exponent = (int) round(log10($min)); $exponent <= (int) round(log10($max)); $exponent++) {
                $tick = 10 ** $exponent;
                $tx = $x($tick);
                $svg[] = sprintf('<line class="grid" x1="%.1F" x2="%.1F" y1="%d" y2="%d"/>', $tx, $tx, $plotTop, $plotBottom);
                $svg[] = sprintf('<text class="ink2" x="%.1F" y="%d" text-anchor="middle">%s</text>', $tx, $plotBottom + 16, self::number($tick));
            }
            $svg[] = sprintf('<line class="axis" x1="%d" x2="%d" y1="%d" y2="%d"/>', self::LEFT, self::WIDTH - 30, $plotBottom, $plotBottom);

            foreach (Runner::OPERATIONS as $row => $operation) {
                $cy = $plotTop + $row * self::ROW + self::ROW / 2;
                $svg[] = sprintf('<text class="ink" x="%d" y="%.1F" text-anchor="end" dominant-baseline="middle">%s</text>', self::LEFT - 10, $cy, self::e(self::LABELS[$operation]));
                $count = count($adapters);
                foreach ($adapters as $i => $name) {
                    $r = $scale['operations'][$operation][$name] ?? null;
                    if ($r === null) {
                        continue;
                    }
                    // a small vertical offset per implementation keeps equal values visible
                    $y = $cy + ($i - ($count - 1) / 2) * 3.5;
                    $svg[] = sprintf('<g><title>%s, %s: p50 %s ms, p95 %s ms, p99 %s ms</title>', self::e($name), self::e(self::LABELS[$operation]), self::number($r['p50_ms']), self::number($r['p95_ms']), self::number($r['p99_ms']));
                    $svg[] = sprintf('<line class="s%d" x1="%.1F" x2="%.1F" y1="%.1F" y2="%.1F" stroke-width="2" stroke-linecap="round" opacity="0.55"/>', $i, $x($r['p50_ms']), $x($r['p95_ms']), $y, $y);
                    $svg[] = self::marker(self::SERIES[$name][2], $x($r['p50_ms']), $y, "s$i").'</g>';
                    if (isset($r['queued'])) {
                        $c = $r['queued']['consistency'];
                        $svg[] = sprintf('<g><title>%s, %s: consistent after p50 %s ms, p95 %s ms</title>%s</g>', self::e($name), self::e(self::LABELS[$operation]), self::number($c['p50_ms']), self::number($c['p95_ms']), self::marker('triangle', $x($c['p50_ms']), $y, "h$i"));
                    }
                }
            }
            $svg[] = sprintf('<text class="ink2" x="%d" y="%d" text-anchor="middle">milliseconds per call (log scale)</text>', self::LEFT + $plotWidth / 2, $plotBottom + 34);
            $top += $panelHeight;
        }
        $svg[] = '</svg>';

        return implode("\n", $svg)."\n";
    }

    private static function marker(string $shape, float $x, float $y, string $class): string
    {
        $r = 4.5;

        return match ($shape) {
            'circle' => sprintf('<circle class="%s" cx="%.1F" cy="%.1F" r="%.1F" stroke-width="1"/>', $class, $x, $y, $r),
            'square' => sprintf('<rect class="%s" x="%.1F" y="%.1F" width="%.1F" height="%.1F" rx="1" stroke-width="1"/>', $class, $x - $r, $y - $r, 2 * $r, 2 * $r),
            'diamond' => sprintf('<path class="%s" d="M%.1F %.1Fl%.1F %.1Fl%.1F %.1Fl%.1F %.1Fz" stroke-width="1"/>', $class, $x, $y - $r - 1, $r + 1, $r + 1, -$r - 1, $r + 1, -$r - 1, -$r - 1),
            'triangle' => sprintf('<path class="%s" d="M%.1F %.1FL%.1F %.1FL%.1F %.1Fz" stroke-width="1.5"/>', $class, $x, $y - $r - 1, $x + $r + 1, $y + $r, $x - $r - 1, $y + $r),
            'cross' => sprintf('<path class="%1$s" d="M%2$.1F %4$.1FH%3$.1FV%6$.1FH%7$.1FV%4$.1FH%8$.1FV%5$.1FH%7$.1FV%9$.1FH%3$.1FV%5$.1FH%2$.1Fz" stroke-width="0.5"/>', $class, $x - $r, $x - 1.6, $y - 1.6, $y + 1.6, $y - $r, $x + 1.6, $x + $r, $y + $r),
        };
    }

    private static function number(float $value): string
    {
        return $value >= 10 ? number_format($value, $value >= 100 ? 0 : 1, '.', '') : rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES);
    }
}
