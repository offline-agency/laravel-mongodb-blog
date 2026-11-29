<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Targets;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TargetsTest extends TestCase
{
    private const PROTECTED = ['blog', 'blog_testing'];

    public function test_the_default_targets_are_accepted(): void
    {
        $targets = Targets::validated('blog_bench_autosync', 'blog_bench_manual', 'blog_bench', self::PROTECTED);

        $this->assertSame('blog_bench_autosync', $targets->autosyncDatabase);
        $this->assertSame('blog_bench_manual', $targets->manualDatabase);
        $this->assertSame('blog_bench', $targets->mysqlDatabase);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function refused(): array
    {
        return [
            'demo database' => ['blog', 'blog_bench_manual', 'blog_bench'],
            'test database' => ['blog_bench_autosync', 'blog_testing', 'blog_bench'],
            'production name' => ['contest_live', 'blog_bench_manual', 'blog_bench'],
            'mysql app database' => ['blog_bench_autosync', 'blog_bench_manual', 'laravel'],
            'prefix only' => ['blog_benchmark', 'blog_bench_manual', 'blog_bench'],
            'upper case' => ['BLOG_BENCH_X', 'blog_bench_manual', 'blog_bench'],
            'injection' => ['blog_bench_x;drop', 'blog_bench_manual', 'blog_bench'],
            'same mongo database twice' => ['blog_bench_x', 'blog_bench_x', 'blog_bench'],
            'protected bench name' => ['blog_bench_demo', 'blog_bench_manual', 'blog_bench'],
        ];
    }

    #[DataProvider('refused')]
    public function test_unsafe_targets_are_refused(string $autosync, string $manual, string $mysql): void
    {
        $this->expectException(InvalidArgumentException::class);

        Targets::validated($autosync, $manual, $mysql, [...self::PROTECTED, 'blog_bench_demo']);
    }

    public function test_a_connection_pointing_elsewhere_is_refused_before_a_reset(): void
    {
        Targets::assertConnected('blog_bench_manual', 'blog_bench_manual');

        $this->expectException(InvalidArgumentException::class);
        Targets::assertConnected('blog_bench_manual', 'blog');
    }
}
