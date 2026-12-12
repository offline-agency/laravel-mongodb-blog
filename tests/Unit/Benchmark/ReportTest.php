<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Charts;
use App\Benchmark\Report;
use App\Benchmark\Runner;
use PHPUnit\Framework\TestCase;

class ReportTest extends TestCase
{
    public function test_the_csv_has_one_row_per_scale_operation_and_implementation(): void
    {
        $report = SampleReport::build(scales: [['categories' => 6, 'links' => 2], ['categories' => 6, 'links' => 1]]);
        $lines = explode("\n", rtrim(Report::csv($report), "\n"));

        $this->assertSame(implode(',', Report::CSV_COLUMNS), $lines[0]);
        $this->assertCount(1 + 2 * 12 * 5, $lines);
        $rows = array_map(fn (string $line) => array_combine(Report::CSV_COLUMNS, str_getcsv($line, escape: '')), array_slice($lines, 1));

        $queuedWrite = array_values(array_filter($rows, fn ($r) => $r['scale'] === 'a60-c6-l2' && $r['operation'] === 'rename_article' && $r['implementation'] === 'mongodb_autosync_queue'))[0];
        $result = $report['scales'][0]['operations']['rename_article']['mongodb_autosync_queue'];
        $this->assertSame((string) $result['p50_ms'], $queuedWrite['p50_ms']);
        $this->assertSame('10', $queuedWrite['samples']);
        $this->assertSame('2', $queuedWrite['repetitions']);
        $this->assertSame((string) $result['queued']['consistency']['p50_ms'], $queuedWrite['consistency_p50_ms']);
        $this->assertSame('1', $queuedWrite['jobs_per_call_p50']);

        // no queued columns for reads and synchronous implementations
        $syncRead = array_values(array_filter($rows, fn ($r) => $r['operation'] === 'read_article_detail' && $r['implementation'] === 'mysql'))[0];
        $this->assertSame('', $syncRead['consistency_p50_ms']);
        $this->assertSame('', $syncRead['jobs_per_call_p50']);
        $this->assertSame(Runner::OPERATIONS, array_values(array_unique(array_map(fn ($r) => $r['operation'], $rows))));
    }

    public function test_csv_values_with_commas_or_quotes_are_quoted(): void
    {
        $report = SampleReport::build(['mysql']);
        $report['profile'] = 'custom, "quoted"';

        $line = explode("\n", Report::csv($report))[1];

        $this->assertStringStartsWith('"custom, ""quoted""",a60-c6-l2,60,6,2,', $line);
        $this->assertSame('custom, "quoted"', str_getcsv($line, escape: '')[0]);
    }

    public function test_the_markdown_summary_has_every_section(): void
    {
        $report = SampleReport::build();
        $report['adapters']['mysql'] += ['durability' => ['innodb_flush_log_at_trx_commit' => '1', 'sync_binlog' => '1', 'log_bin' => null], 'transaction_isolation' => 'REPEATABLE-READ'];
        $report['adapters']['mongodb_autosync'] += ['topology' => 'standalone', 'write_concern' => ['w' => 'majority', 'wtimeout' => 0], 'client_write_concern' => ['j' => true]];
        $report['adapters']['mongodb_manual'] += ['write_concern' => 'implicit server default', 'client_write_concern' => 'none set'];
        $report['adapters']['mongodb_referenced'] += ['write_concern' => 'implicit server default'];
        $report['scales'][0]['plans']['read_article_detail']['mysql']['examined'] = null;

        $markdown = Report::markdown($report, 'ci.json');

        $this->assertStringStartsWith("# Blog benchmark: ci profile\n", $markdown);
        $this->assertStringContainsString('read from [`ci.json`](ci.json)', $markdown);
        $this->assertStringContainsString('| Status | passed, 0 errors, 0 timeouts |', $markdown);
        $this->assertStringContainsString('| Host | Apple M4 Pro, 14 cores, 24 GB |', $markdown);
        $this->assertStringContainsString('offline-agency/laravel-mongo-auto-sync v4.1.0 (abcdef0), local/package dev-main |', $markdown);
        $this->assertStringContainsString('| Parameters | seed 42, 1 warm-up + 5 measured samples, 2 repetition(s), bulk size 2, batch size 3, worker poll 0.01 s, durability default, link order strict |', $markdown);
        $this->assertStringContainsString('| MySQL (`mysql`) | the mysql implementation; MySQL 8.4.13; innodb_flush_log_at_trx_commit=1, sync_binlog=1, log_bin=n/a, REPEATABLE-READ |', $markdown);
        $this->assertStringContainsString('AutoSync sync (`mongodb_autosync`) | the mongodb_autosync implementation; MongoDB 8.0.40; standalone, server default write concern {"w":"majority","wtimeout":0}, client write concern {"j":true} |', $markdown);
        $this->assertStringContainsString('; MongoDB, server default write concern implicit server default, client write concern none set |', $markdown);
        $this->assertStringContainsString('| AutoSync queue (`mongodb_autosync_queue`) | the mongodb_autosync_queue implementation; MongoDB 8.0.40 |', $markdown);
        $this->assertStringNotContainsString('Link order:', $markdown);

        foreach ([
            '## 60 articles, 6 categories, 2 links per article (20 articles per category)',
            '### Latency p50 in ms [range of the repetitions], database commands per call',
            '### Tail latency: p95 / p99 in ms',
            '### Mean ± standard deviation in ms, and operations per second of one client',
            '### Queued AutoSync: response, job and consistency',
            '### Where the time goes: difference of the p50, in ms (ratio)',
            '### PHP memory: peak heap growth during one call, p50 / max in KiB',
            '### Data and index size after the run',
            '### Query plans of the reads (first sample): index used, documents or rows examined',
            '## Commands per call, by type',
            '| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |',
        ] as $heading) {
            $this->assertStringContainsString($heading, $markdown);
        }
        // every operation is a row of the latency table; reads have no queued row
        foreach (Charts::LABELS as $label) {
            $this->assertMatchesRegularExpression('/^\| '.preg_quote($label, '/').' \| [0-9.]+ \[/m', $markdown);
        }
        $this->assertMatchesRegularExpression('/^\| Rename article \| [0-9.]+ \/ [0-9.]+ \| 1 \| 2\.00 \/ 2\.00 \| 10\.00 \/ 10\.00 \/ 10\.00 \| [0-9.]+ \/ [0-9.]+ \|$/m', $markdown);
        $this->assertDoesNotMatchRegularExpression('/^\| Article detail \(by slug\) \| [0-9.]+ \/ [0-9.]+ \| \d+ \|/m', $markdown);
        $this->assertStringContainsString('| Article detail (by slug) | read_article_detail_index · — | read_article_detail_index · 1 |', $markdown);
        $this->assertStringContainsString('| MySQL | 0 MB | 0 MB |', $markdown);
        $this->assertStringContainsString('| Create article | 1 op | 1 op | 1 op | 1 op | 1 op |', $markdown);
        $this->assertMatchesRegularExpression('/^\| Bulk delete \| [+-]\d+\.\d\d \(×[0-9.]+\) \| [+-]\d+\.\d\d \(×[0-9.]+\) \| [+-]\d+\.\d\d \(×[0-9.]+\) \|$/m', $markdown);
    }

    public function test_a_subset_of_implementations_drops_the_sections_it_cannot_fill(): void
    {
        $report = SampleReport::build(['mysql', 'mongodb_autosync_queue'], [['categories' => 6, 'links' => 2], ['categories' => 6, 'links' => 1]], 1);
        unset($report['environment']['parameters'], $report['environment']['host']);
        // an implementation that has no result for an operation (in a table that is not the commands-by-type one)
        unset($report['scales'][0]['operations']['create_article']['mysql']);

        $markdown = Report::markdown($report);

        $this->assertStringNotContainsString('| Parameters |', $markdown);
        $this->assertStringContainsString('| Host | not declared |', $markdown);
        $this->assertStringContainsString('[`report.json`](report.json)', $markdown);
        $this->assertStringNotContainsString('### Where the time goes', $markdown);
        $this->assertStringContainsString('### Queued AutoSync', $markdown);
        // no synchronous AutoSync to compare with
        $this->assertMatchesRegularExpression('/^\| Rename article \| .* \| — \|$/m', $markdown);
        $this->assertMatchesRegularExpression('/^\| Create article \| — \| [0-9.]+ \[/m', $markdown);
        $this->assertStringContainsString('## 60 articles, 6 categories, 2 links per article', $markdown);

        $single = SampleReport::build(['mysql', 'mongodb_manual'], [['categories' => 6, 'links' => 1]], 1);
        $markdown = Report::markdown($single);
        $this->assertStringContainsString('1 link per article', $markdown);
        $this->assertStringNotContainsString('### Queued AutoSync', $markdown);
        // MySQL and manual copies form none of the three compared pairs
        $this->assertStringNotContainsString('### Where the time goes', $markdown);
    }

    public function test_the_unordered_link_policy_is_explained_with_its_counts(): void
    {
        $report = SampleReport::build(repeat: 1, strict: false);
        $markdown = Report::markdown($report);
        $lost = $report['scales'][0]['link_order']['order_only_differences']['mongodb_referenced'];

        $this->assertGreaterThan(0, $lost);
        $this->assertStringContainsString('link order unordered |', $markdown);
        $this->assertStringContainsString("Reads or stored states that matched only once the order of the categories was ignored: MongoDB refs $lost.", $markdown);

        $report['scales'][0]['link_order']['order_only_differences'] = array_map(fn () => 0, $report['scales'][0]['link_order']['order_only_differences']);
        $this->assertStringContainsString('no implementation changed the order of an article\'s categories.', Report::markdown($report));
    }

    public function test_the_tables_do_not_depend_on_the_locale(): void
    {
        $report = SampleReport::build(repeat: 1);
        $csv = Report::csv($report);
        $markdown = Report::markdown($report);
        $previous = setlocale(LC_ALL, '0');
        $locale = setlocale(LC_ALL, 'de_DE.UTF-8', 'de_DE.utf8', 'de_DE', 'fr_FR.UTF-8', 'it_IT.UTF-8');
        if ($locale === false || localeconv()['decimal_point'] !== ',') {
            setlocale(LC_ALL, $previous);
            $this->markTestSkipped('No locale with a decimal comma is installed (the CI tests job installs de_DE.UTF-8).');
        }
        try {
            $this->assertSame($csv, Report::csv($report));
            $this->assertSame($markdown, Report::markdown($report));
        } finally {
            setlocale(LC_ALL, $previous);
        }
    }
}
