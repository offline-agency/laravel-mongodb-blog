<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Charts;
use App\Benchmark\Runner;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

class ChartsTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        $report = SampleReport::build(scales: [['categories' => 6, 'links' => 2], ['categories' => 6, 'links' => 1]], repeat: 1);
        // values over three orders of magnitude: ticks at 0.01 ... 1000
        $report['scales'][0]['operations']['rename_category']['mysql']['p95_ms'] = 250.0;
        $report['scales'][0]['operations']['read_article_detail']['mysql']['p50_ms'] = 0.0123;
        $report['profile'] = 'ci <&>';

        return $report;
    }

    private function parse(string $svg): DOMXPath
    {
        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($svg, LIBXML_NONET), 'the chart is well-formed XML');
        $this->assertSame('svg', $document->documentElement->localName);
        $this->assertSame('http://www.w3.org/2000/svg', $document->documentElement->namespaceURI);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('s', 'http://www.w3.org/2000/svg');

        return $xpath;
    }

    public function test_the_chart_is_valid_svg_with_one_mark_per_result(): void
    {
        $report = $this->report();
        $svg = Charts::latency($report);
        $xpath = $this->parse($svg);

        // 2 scales x 12 operations x 5 implementations, plus the hollow consistency marker of the queued writes
        $this->assertSame(2 * 12 * 5 + 2 * 8, $xpath->query('//s:g')->length);
        $this->assertSame(2 * 12 * 5, $xpath->query('//s:g/s:line')->length);
        foreach (Charts::LABELS as $label) {
            $this->assertSame(2, $xpath->query('//s:text[.="'.$label.'"]')->length, $label);
        }
        // the legend names every implementation, each with its own shape
        foreach (SampleReport::ADAPTERS as $name) {
            $this->assertSame(1, $xpath->query('//s:text[.="'.$name.'"]')->length, $name);
        }
        $this->assertGreaterThan(0, $xpath->query('//s:circle')->length);
        $this->assertGreaterThan(0, $xpath->query('//s:rect[@class]')->length);
        $this->assertStringContainsString('stroke-width="0.5"', $svg); // the cross
        $this->assertStringContainsString('class="h3"', $svg); // hollow queued marker
        // the escaped profile and the tick labels below 1, between 10 and 100, and above 100
        $this->assertStringContainsString('ci &lt;&amp;&gt; profile, seed 42', $svg);
        foreach (['0.01', '0.1', '1', '10.0', '100', '1000'] as $tick) {
            $this->assertSame(2, $xpath->query('//s:text[@text-anchor="middle" and .="'.$tick.'"]')->length, "tick $tick");
        }
        $this->assertStringContainsString('<title>mysql, Rename category: p50 ', $svg);
        $this->assertMatchesRegularExpression('/p95 250 ms/', $svg);
        $this->assertStringContainsString('@media (prefers-color-scheme: dark)', $svg);
    }

    public function test_a_missing_result_is_left_out(): void
    {
        $report = $this->report();
        unset($report['scales'][1]['operations']['delete_article']['mongodb_manual']);

        $xpath = $this->parse(Charts::latency($report));

        $this->assertSame(2 * 12 * 5 - 1, $xpath->query('//s:g/s:line')->length);
        $this->assertCount(12, Runner::OPERATIONS);
    }

    public function test_every_number_in_the_markup_uses_a_dot(): void
    {
        $svg = Charts::latency($this->report());

        preg_match_all('/\s(?:x|y|x1|x2|y1|y2|cx|cy|r|width|height|d)="([^"]*)"/', $svg, $attributes);
        $this->assertNotEmpty($attributes[1]);
        foreach ($attributes[1] as $value) {
            $this->assertDoesNotMatchRegularExpression('/\d,\d/', $value);
        }
    }

    public function test_the_numbers_do_not_depend_on_the_locale(): void
    {
        $report = $this->report();
        $reference = Charts::latency($report);
        $previous = setlocale(LC_ALL, '0');
        $locale = setlocale(LC_ALL, 'de_DE.UTF-8', 'de_DE.utf8', 'de_DE', 'fr_FR.UTF-8', 'it_IT.UTF-8');
        if ($locale === false || localeconv()['decimal_point'] !== ',') {
            setlocale(LC_ALL, $previous);
            $this->markTestSkipped('No locale with a decimal comma is installed (the CI tests job installs de_DE.UTF-8).');
        }
        try {
            // a locale-aware %f would now print 12,5
            $this->assertSame('12,5', sprintf('%.1f', 12.5));
            $this->assertSame($reference, Charts::latency($report));
        } finally {
            setlocale(LC_ALL, $previous);
        }
    }
}
