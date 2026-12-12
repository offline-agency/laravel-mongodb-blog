<?php

namespace App\Console\Commands;

use App\Benchmark\Charts;
use App\Benchmark\Report;
use Illuminate\Console\Command;

/**
 * Rebuilds the CSV, the markdown summary and the SVG chart of a blog:benchmark run from its raw JSON,
 * so every published table and chart can be reproduced from the published data alone.
 */
class BlogBenchmarkReport extends Command
{
    protected $signature = 'blog:benchmark-report
        {json : the JSON report written by blog:benchmark}
        {--output= : directory for the rebuilt files (default: next to the JSON)}';

    protected $description = 'Rebuild the CSV, markdown and SVG of a blog:benchmark report from its JSON';

    public function handle(): int
    {
        $path = (string) $this->argument('json');
        $report = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($report) || ($report['schema'] ?? null) !== 2 || ! isset($report['scales'], $report['environment'], $report['adapters'])) {
            $this->error("$path is not a blog:benchmark report (schema 2).");

            return self::INVALID;
        }

        $directory = rtrim((string) ($this->option('output') ?: dirname($path)), '/');
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        $base = $directory.'/'.basename($path, '.json');
        file_put_contents("$base.csv", Report::csv($report));
        file_put_contents("$base.md", Report::markdown($report, basename($path)));
        file_put_contents("$base.svg", Charts::latency($report));
        $this->info("Rebuilt $base.csv, $base.md and $base.svg");

        return self::SUCCESS;
    }
}
