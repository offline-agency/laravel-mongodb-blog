<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Fixtures;
use App\Benchmark\Runner;
use ArrayObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class RunnerTest extends TestCase
{
    private function fixtures(int $seed = 42): Fixtures
    {
        return new Fixtures($seed, 60, 6, 2, 1, 5, ['a.jpg'], 2, 3);
    }

    public function test_agreeing_implementations_produce_every_sample_plan_and_size(): void
    {
        $a = new InMemoryAdapter('a');
        $queued = new InMemoryAdapter('queued', asynchronous: true);
        $run = (new Runner([$a, $queued]))->run($this->fixtures());

        $this->assertEqualsCanonicalizing(Runner::OPERATIONS, $run['operation_order']);
        $this->assertSame($run['operation_order'], array_keys($run['operations']));
        foreach ($run['operations'] as $operation => $results) {
            $this->assertSame(['a', 'queued'], array_keys($results));
            foreach ($results as $samples) {
                // the warm-up sample is run and checked, but not kept
                foreach (['latency_ms', 'commands', 'memory_bytes', 'consistency_ms', 'job_ms', 'jobs'] as $key) {
                    $this->assertCount(5, $samples[$key], "$operation $key");
                }
                $this->assertSame(['total' => 1, 'by_command' => ['op' => 1]], $samples['commands'][0]);
            }
            // a synchronous implementation is consistent when its call returns
            $this->assertSame($results['a']['latency_ms'], $results['a']['consistency_ms']);
            $this->assertSame([0, 0, 0, 0, 0], $results['a']['jobs']);
            $write = ! in_array($operation, Runner::READS, true);
            $this->assertSame($write ? [1, 1, 1, 1, 1] : [0, 0, 0, 0, 0], $results['queued']['jobs'], $operation);
            $this->assertSame([10.0, 10.0, 10.0, 10.0, 10.0], $results['queued']['consistency_ms']);
        }

        $this->assertSame(Runner::READS, array_keys($run['plans']));
        $this->assertSame(['indexes' => ['read_category_page_index'], 'full_scan' => false, 'examined' => 1, 'returned' => 1], $run['plans']['read_category_page']['queued']);
        $this->assertSame(['a', 'queued'], array_keys($run['storage']));
        // 60 seeded + 6 created + 6 x 3 imported - 6 deleted - 6 x 2 deleted in bulk
        $this->assertSame(['data_bytes' => 6600, 'index_bytes' => 660], $run['storage']['a']);
        // activated before every timed call and every check, never set up twice
        $this->assertSame(1, $a->setUps);
        $this->assertGreaterThan(12 * 6, $a->activations);
    }

    public function test_the_same_seed_and_repetition_give_the_same_order_of_operations_and_implementations(): void
    {
        $order = function (int $seed, int $repetition): array {
            $log = new ArrayObject;
            $run = (new Runner([new InMemoryAdapter('a', log: $log), new InMemoryAdapter('b', log: $log), new InMemoryAdapter('c', log: $log)]))
                ->run($this->fixtures($seed), $repetition);

            return [$run['operation_order'], $log->getArrayCopy()];
        };

        $this->assertSame($order(42, 1), $order(42, 1));
        // another repetition shuffles again (12! orders of the operations: these differ for seed 42)
        $this->assertNotSame($order(42, 1)[0], $order(42, 2)[0]);
        $this->assertNotSame($order(42, 1)[1], $order(42, 2)[1]);
        $this->assertNotSame($order(42, 1)[1], $order(43, 1)[1]);
    }

    public function test_sample_i_runs_on_every_implementation_before_sample_i_plus_one(): void
    {
        $log = new ArrayObject;
        $names = ['a', 'b', 'c'];
        $adapters = array_map(fn (string $name) => new InMemoryAdapter($name, log: $log), $names);
        $run = (new Runner($adapters))->run($this->fixtures());

        $calls = $log->getArrayCopy();
        // warm-up + measured samples, every operation, every implementation
        $this->assertCount(12 * 6 * 3, $calls);
        $firsts = [];
        foreach (array_chunk($calls, 3) as $k => $round) {
            $operations = array_unique(array_map(fn (string $call) => explode(':', $call)[0], $round));
            $this->assertCount(1, $operations, "round $k mixes operations");
            $this->assertSame($run['operation_order'][intdiv($k, 6)], reset($operations));
            $adapterNames = array_map(fn (string $call) => explode(':', $call)[1], $round);
            $this->assertEqualsCanonicalizing($names, $adapterNames, "round $k");
            $firsts[] = $adapterNames[0];
        }
        // the implementation that goes first changes from sample to sample
        $this->assertCount(3, array_unique($firsts));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function faults(): array
    {
        return [
            'different read result' => ['read', ': b differs from a'],
            'copy not renamed' => ['stale-copy', 'rename_article #0: article'],
            'copy left in the old category' => ['orphan', 'reassign_article #0: article'],
            'wrong value written' => ['wrong-date', 'bulk_update_articles #0: article'],
            'category copies not renamed' => ['stale-category', 'rename_category #0: category'],
            'read that scans the whole collection' => ['full-scan', 'scans the whole collection or table'],
            'broken integrity after seeding' => ['corrupt', 'after seeding: b is inconsistent (1 problems)'],
        ];
    }

    #[DataProvider('faults')]
    public function test_a_disagreeing_implementation_aborts_the_run(string $fault, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        (new Runner([new InMemoryAdapter('a'), new InMemoryAdapter('b', $fault)]))->run($this->fixtures());
    }

    public function test_the_reference_is_the_first_implementation_of_the_list_and_the_message_names_it(): void
    {
        // with seed 42 the first differing sample runs b before a: the message used to name the first adapter
        // of the shuffled order ("b differs from b") instead of the reference
        try {
            (new Runner([new InMemoryAdapter('a'), new InMemoryAdapter('b', 'read')]))->run($this->fixtures());
            $this->fail('the run should have stopped');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(': b differs from a', $exception->getMessage());
            $this->assertStringNotContainsString('b differs from b', $exception->getMessage());
        }
    }

    public function test_a_lost_link_order_fails_the_strict_run(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reassign_article #');

        (new Runner([new InMemoryAdapter('a'), new InMemoryAdapter('b', 'link-order')]))->run($this->fixtures());
    }

    public function test_the_unordered_policy_accepts_and_counts_a_lost_link_order_only(): void
    {
        $run = (new Runner([new InMemoryAdapter('a'), new InMemoryAdapter('b', 'link-order')], null, false))->run($this->fixtures());

        $this->assertSame('unordered', $run['link_order']['policy']);
        $this->assertSame(0, $run['link_order']['order_only_differences']['a']);
        $this->assertGreaterThan(0, $run['link_order']['order_only_differences']['b']);

        $strict = (new Runner([new InMemoryAdapter('a'), new InMemoryAdapter('b')]))->run($this->fixtures());
        $this->assertSame(['policy' => 'strict', 'order_only_differences' => ['a' => 0, 'b' => 0]], $strict['link_order']);
    }

    public function test_the_unordered_policy_still_fails_on_any_other_difference(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('rename_article #0: article');

        (new Runner([new InMemoryAdapter('a'), new InMemoryAdapter('b', 'stale-copy')], null, false))->run($this->fixtures());
    }

    public function test_a_read_that_returns_nothing_aborts_the_run(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('read_article_detail #0 returned nothing');

        (new Runner([new InMemoryAdapter('a', 'missing'), new InMemoryAdapter('b', 'missing')]))->run($this->fixtures());
    }

    public function test_progress_is_reported_line_by_line(): void
    {
        $lines = [];
        $run = (new Runner([new InMemoryAdapter('a')], function (string $line) use (&$lines) {
            $lines[] = $line;
        }))->run($this->fixtures());

        $this->assertSame('scale a60-c6-l2, repetition 1: seeding 60 articles, 6 categories, 2 link(s) per article', $lines[0]);
        $this->assertSame(array_map(fn (string $operation) => "  $operation", $run['operation_order']), array_slice($lines, 1, 12));
        $this->assertSame('  checking the touched articles and a sample of the others on every adapter', end($lines));
    }
}
