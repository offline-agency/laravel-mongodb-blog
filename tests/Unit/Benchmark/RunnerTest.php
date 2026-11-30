<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Fixtures;
use App\Benchmark\Runner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class RunnerTest extends TestCase
{
    private function fixtures(): Fixtures
    {
        return new Fixtures(42, 60, 6, 2, 1, 5, ['a.jpg']);
    }

    public function test_agreeing_implementations_produce_a_report(): void
    {
        $report = (new Runner([new InMemoryAdapter('a'), new InMemoryAdapter('b')]))->run($this->fixtures());

        $this->assertSame('c6-l2', $report['name']);
        $this->assertSame(Runner::OPERATIONS, array_keys($report['operations']));
        foreach ($report['operations'] as $results) {
            $this->assertSame(['a', 'b'], array_keys($results));
            $this->assertSame(5, $results['a']['samples']);
            $this->assertSame(1.0, $results['b']['db_commands']['per_call_p50']);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function faults(): array
    {
        return [
            'different read result' => ['read', 'read_article_detail #0: b differs'],
            'copy not renamed' => ['stale-copy', 'rename_article #0: article'],
            'copy left in the old category' => ['orphan', 'reassign_article #0: article'],
        ];
    }

    public function test_a_read_that_returns_nothing_fails_the_run(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('read_article_detail #0 returned nothing');

        (new Runner([new InMemoryAdapter('a', 'missing'), new InMemoryAdapter('b', 'missing')]))->run($this->fixtures());
    }

    public function test_broken_integrity_fails_the_run(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('b is inconsistent (1 problems)');

        (new Runner([new InMemoryAdapter('a'), new InMemoryAdapter('b', 'corrupt')]))->run($this->fixtures());
    }

    public function test_progress_is_reported_line_by_line(): void
    {
        $lines = [];
        (new Runner([new InMemoryAdapter('a')], function (string $line) use (&$lines) {
            $lines[] = $line;
        }))->run($this->fixtures());

        $this->assertContains('  checking every article on every adapter', $lines);
    }

    #[DataProvider('faults')]
    public function test_a_disagreeing_implementation_fails_the_run(string $fault, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        (new Runner([new InMemoryAdapter('a'), new InMemoryAdapter('b', $fault)]))->run($this->fixtures());
    }
}
