<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Targets;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TargetsTest extends TestCase
{
    private const PROTECTED = ['blog', 'blog_testing', 'blog_bench_demo'];

    private const DEFAULTS = [
        'autosync' => 'blog_bench_autosync',
        'queue' => 'blog_bench_queue',
        'manual' => 'blog_bench_manual',
        'plain' => 'blog_bench_plain',
    ];

    public function test_the_default_targets_are_accepted(): void
    {
        $targets = Targets::validated(self::DEFAULTS, 'blog_bench', self::PROTECTED);

        foreach (self::DEFAULTS as $role => $database) {
            $this->assertSame($database, $targets->mongodb($role));
        }
        $this->assertSame('blog_bench', $targets->mysqlDatabase);
    }

    /**
     * @return array<string, array{array<string, string>, string, string}>
     */
    public static function refused(): array
    {
        return [
            'demo database' => [['autosync' => 'blog'], 'blog_bench', 'must match blog_bench[_suffix]'],
            'test database' => [['manual' => 'blog_testing'], 'blog_bench', 'must match blog_bench[_suffix]'],
            'production name' => [['queue' => 'contest_live'], 'blog_bench', '"contest_live" as the MongoDB (queue)'],
            'mysql app database' => [[], 'laravel', '"laravel" as the MySQL'],
            'prefix only' => [['plain' => 'blog_benchmark'], 'blog_bench', 'must match'],
            'upper case' => [['autosync' => 'BLOG_BENCH_X'], 'blog_bench', 'must match'],
            'injection' => [['autosync' => 'blog_bench_x;drop'], 'blog_bench', 'must match'],
            'empty name' => [['queue' => ''], 'blog_bench', 'must match'],
            'protected bench name' => [['manual' => 'blog_bench_demo'], 'blog_bench', 'it is the demo or the test database'],
            'protected mysql name' => [[], 'blog_bench_demo', 'it is the demo or the test database'],
            'same mongo database twice' => [['queue' => 'blog_bench_autosync'], 'blog_bench', '"blog_bench_autosync" is used more than once'],
            'plain shares the manual one' => [['plain' => 'blog_bench_manual'], 'blog_bench', 'must be different databases'],
        ];
    }

    /**
     * @param  array<string, string>  $override
     */
    #[DataProvider('refused')]
    public function test_unsafe_targets_are_refused(array $override, string $mysql, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Targets::validated($override + self::DEFAULTS, $mysql, self::PROTECTED);
    }

    public function test_a_connection_pointing_elsewhere_is_refused_before_a_reset(): void
    {
        Targets::assertConnected('blog_bench_manual', 'blog_bench_manual');

        foreach (['blog', 'blog_bench_plain', 'blog_testing'] as $actual) {
            try {
                Targets::assertConnected('blog_bench_manual', $actual);
                $this->fail("$actual accepted");
            } catch (InvalidArgumentException $exception) {
                $this->assertSame("Refusing to reset \"$actual\": the benchmark expected \"blog_bench_manual\".", $exception->getMessage());
            }
        }

        // even an expected name outside the pattern cannot be reset
        $this->expectException(InvalidArgumentException::class);
        Targets::assertConnected('blog', 'blog');
    }
}
