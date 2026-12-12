<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\Fixtures;
use App\Benchmark\Runner;
use App\Benchmark\Summary;
use PHPUnit\Framework\TestCase;

class SummaryTest extends TestCase
{
    /**
     * @param  array<string, list<mixed>>  $samples  key => values of one operation and adapter
     * @return array<string, mixed>
     */
    private static function runOf(array $samples, string $policy = 'strict', int $orderOnly = 0): array
    {
        $operations = [];
        foreach (Runner::OPERATIONS as $operation) {
            $operations[$operation] = ['sync' => $samples, 'queued' => $samples];
        }

        return [
            'operation_order' => array_reverse(Runner::OPERATIONS),
            'operations' => $operations,
            'plans' => ['read_article_detail' => ['sync' => ['indexes' => ['x'], 'full_scan' => false, 'examined' => 1, 'returned' => 1]]],
            'storage' => ['sync' => ['data_bytes' => 1, 'index_bytes' => 2], 'queued' => ['data_bytes' => 3, 'index_bytes' => 4]],
            'link_order' => ['policy' => $policy, 'order_only_differences' => ['sync' => 0, 'queued' => $orderOnly]],
        ];
    }

    public function test_repetitions_are_pooled_and_each_p50_is_kept(): void
    {
        $fixtures = new Fixtures(42, 60, 6, 2, 1, 5, ['a.jpg'], 2, 3);
        $command = fn (int $total, array $by) => ['total' => $total, 'by_command' => $by];
        $first = self::runOf([
            'latency_ms' => [1.0, 2.0, 3.0],
            'commands' => [$command(2, ['find' => 2]), $command(3, ['find' => 2, 'update' => 1]), $command(2, ['find' => 2])],
            'memory_bytes' => [1024, 2048, 3072],
            'consistency_ms' => [5.0, 6.0, 7.0],
            'job_ms' => [1.0, 1.0, 1.0],
            'jobs' => [1, 1, 1],
        ], 'unordered', 2);
        $second = self::runOf([
            'latency_ms' => [10.0],
            'commands' => [$command(4, ['insert' => 4])],
            'memory_bytes' => [4096],
            'consistency_ms' => [20.0],
            'job_ms' => [3.0],
            'jobs' => [3],
        ], 'unordered', 1);
        $second['storage']['sync']['data_bytes'] = 99;

        $scale = Summary::scale($fixtures, [$first, $second], ['queued']);

        $this->assertSame('a60-c6-l2', $scale['name']);
        $this->assertSame(20.0, $scale['articles_per_category']);
        $this->assertSame(2, $scale['repetitions']);
        $this->assertSame([array_reverse(Runner::OPERATIONS), array_reverse(Runner::OPERATIONS)], $scale['operation_order']);
        // the last repetition's sizes, the first repetition's plans
        $this->assertSame(99, $scale['storage_after_run']['sync']['data_bytes']);
        $this->assertSame(['x'], $scale['plans']['read_article_detail']['sync']['indexes']);
        $this->assertSame(['policy' => 'unordered', 'order_only_differences' => ['sync' => 0, 'queued' => 3]], $scale['link_order']);

        $write = $scale['operations']['create_article'];
        $this->assertSame(4, $write['sync']['samples']);
        $this->assertSame(2.5, $write['sync']['p50_ms']);
        $this->assertSame([2.0, 10.0], $write['sync']['p50_by_repetition_ms']);
        $this->assertSame(['p50_kib' => 2.5, 'max_kib' => 4.0], $write['sync']['memory']);
        $this->assertSame(['per_call_p50' => 2.5, 'per_call_max' => 4, 'by_command_per_call' => ['find' => 1.5, 'insert' => 1.0, 'update' => 0.25]], $write['sync']['db_commands']);
        $this->assertArrayNotHasKey('queued', $write['sync']);

        // only the writes of an asynchronous implementation have a queued part
        $this->assertSame(6.5, $write['queued']['queued']['consistency']['p50_ms']);
        $this->assertSame(1.0, $write['queued']['queued']['job']['p50_ms']);
        $this->assertSame(1.0, $write['queued']['queued']['jobs_per_call_p50']);
        $this->assertSame(3, $write['queued']['queued']['jobs_per_call_max']);
        $this->assertArrayNotHasKey('queued', $scale['operations']['read_article_detail']['queued']);
    }

    public function test_runs_without_a_link_order_record_count_as_strict(): void
    {
        $samples = ['latency_ms' => [1.0], 'commands' => [['total' => 1, 'by_command' => ['find' => 1]]], 'memory_bytes' => [0], 'consistency_ms' => [1.0], 'job_ms' => [0.0], 'jobs' => [0]];
        $run = self::runOf($samples);
        unset($run['link_order']);

        $scale = Summary::scale(new Fixtures(42, 60, 6, 2, 1, 5, ['a.jpg'], 2, 3), [$run], []);

        $this->assertSame(['policy' => 'strict', 'order_only_differences' => ['sync' => 0, 'queued' => 0]], $scale['link_order']);
    }
}
