<?php

namespace Tests\Feature\Benchmark;

use App\Benchmark\Charts;
use App\Benchmark\Report;
use Illuminate\Filesystem\Filesystem;
use Tests\TestCase;
use Tests\Unit\Benchmark\SampleReport;

/**
 * blog:benchmark-report: the CSV, markdown and SVG of a run rebuilt from its JSON alone.
 * BenchmarkCommandTest checks that the rebuilt files equal the ones blog:benchmark wrote.
 */
class BenchmarkReportCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/blog-benchmark-report-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function writeReport(array $report, string $name = 'run.json'): string
    {
        $path = "$this->directory/$name";
        file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n");

        return $path;
    }

    public function test_the_files_are_written_next_to_the_json(): void
    {
        $report = SampleReport::build(repeat: 1);
        $path = $this->writeReport($report);

        $this->artisan('blog:benchmark-report', ['json' => $path])
            ->expectsOutputToContain("Rebuilt $this->directory/run.csv")
            ->assertExitCode(0);

        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertSame(Report::csv($decoded), file_get_contents("$this->directory/run.csv"));
        $this->assertSame(Report::markdown($decoded, 'run.json'), file_get_contents("$this->directory/run.md"));
        $this->assertSame(Charts::latency($decoded), file_get_contents("$this->directory/run.svg"));
    }

    public function test_an_output_directory_is_created(): void
    {
        $path = $this->writeReport(SampleReport::build(['mysql', 'mongodb_manual'], repeat: 1));

        $this->artisan('blog:benchmark-report', ['json' => $path, '--output' => "$this->directory/out/deeper/"])->assertExitCode(0);

        foreach (['csv', 'md', 'svg'] as $extension) {
            $this->assertFileExists("$this->directory/out/deeper/run.$extension");
            $this->assertFileDoesNotExist("$this->directory/run.$extension");
        }
    }

    public function test_a_missing_file_is_refused(): void
    {
        $this->artisan('blog:benchmark-report', ['json' => "$this->directory/nothing.json"])
            ->expectsOutputToContain('is not a blog:benchmark report (schema 2).')
            ->assertExitCode(2);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notReports(): array
    {
        return [
            'not JSON' => ['{oops'],
            'a JSON scalar' => ['42'],
            'the first schema' => ['{"schema": 1, "scales": [], "environment": {}, "adapters": {}}'],
            'no schema' => ['{"scales": [], "environment": {}, "adapters": {}}'],
            'schema as a string' => ['{"schema": "2", "scales": [], "environment": {}, "adapters": {}}'],
            'no scales' => ['{"schema": 2, "environment": {}, "adapters": {}}'],
            'no environment' => ['{"schema": 2, "scales": [], "adapters": {}}'],
            'no adapters' => ['{"schema": 2, "scales": [], "environment": {}}'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notReports')]
    public function test_anything_but_a_schema_2_report_is_refused(string $contents): void
    {
        file_put_contents("$this->directory/bad.json", $contents);

        $this->artisan('blog:benchmark-report', ['json' => "$this->directory/bad.json"])
            ->expectsOutputToContain('bad.json is not a blog:benchmark report (schema 2).')
            ->assertExitCode(2);

        $this->assertFileDoesNotExist("$this->directory/bad.csv");
    }
}
