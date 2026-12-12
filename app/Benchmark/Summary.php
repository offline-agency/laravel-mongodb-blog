<?php

namespace App\Benchmark;

/**
 * Turns the raw samples of the repetitions of one scale into the report entry: the samples of
 * every repetition are pooled for the percentiles, and the p50 of each repetition is kept to show
 * how much the runs differ.
 */
final class Summary
{
    /**
     * @param  list<array{operation_order: list<string>, operations: array<string, array<string, array<string, list<mixed>>>>, plans: array<string, mixed>, storage: array<string, mixed>}>  $runs
     * @param  list<string>  $asynchronous  adapters whose writes complete in a queue worker
     * @return array<string, mixed>
     */
    public static function scale(Fixtures $fixtures, array $runs, array $asynchronous): array
    {
        $operations = [];
        foreach (Runner::OPERATIONS as $operation) {
            foreach (array_keys($runs[0]['operations'][$operation]) as $adapter) {
                $pooled = fn (string $key) => array_merge(...array_map(fn (array $run) => $run['operations'][$operation][$adapter][$key], $runs));
                $latency = $pooled('latency_ms');
                $entry = Stats::latency($latency) + [
                    'p50_by_repetition_ms' => array_map(fn (array $run) => round(Stats::median($run['operations'][$operation][$adapter]['latency_ms']), 3), $runs),
                    'memory' => Stats::memory($pooled('memory_bytes')),
                    'db_commands' => self::commandSummary($pooled('commands')),
                ];
                if (in_array($adapter, $asynchronous, true) && ! in_array($operation, Runner::READS, true)) {
                    $jobs = $pooled('jobs');
                    $entry['queued'] = [
                        'consistency' => Stats::latency($pooled('consistency_ms')),
                        'job' => Stats::latency($pooled('job_ms')),
                        'jobs_per_call_p50' => Stats::median($jobs),
                        'jobs_per_call_max' => max($jobs),
                    ];
                }
                $operations[$operation][$adapter] = $entry;
            }
        }

        return [
            'name' => $fixtures->name(),
            'articles' => $fixtures->articleCount,
            'categories' => $fixtures->categoryCount,
            'links_per_article' => $fixtures->links,
            'articles_per_category' => round($fixtures->articleCount * $fixtures->links / $fixtures->categoryCount, 1),
            'warmup' => $fixtures->warmup,
            'samples' => $fixtures->samples,
            'bulk_size' => $fixtures->bulkSize,
            'batch_size' => $fixtures->batchSize,
            'repetitions' => count($runs),
            'operation_order' => array_column($runs, 'operation_order'),
            'operations' => $operations,
            'plans' => $runs[0]['plans'],
            'storage_after_run' => end($runs)['storage'],
            'link_order' => [
                'policy' => $runs[0]['link_order']['policy'] ?? 'strict',
                // reads and stored states that equalled the expected ones only once the order of the categories was ignored
                'order_only_differences' => array_map(
                    fn (string $adapter) => array_sum(array_map(fn (array $run) => $run['link_order']['order_only_differences'][$adapter] ?? 0, $runs)),
                    array_combine(array_keys($runs[0]['operations'][Runner::OPERATIONS[0]]), array_keys($runs[0]['operations'][Runner::OPERATIONS[0]])),
                ),
            ],
        ];
    }

    /**
     * @param  list<array{total: int, by_command: array<string, int>}>  $counts
     * @return array{per_call_p50: float, per_call_max: int, by_command_per_call: array<string, float>}
     */
    public static function commandSummary(array $counts): array
    {
        $byCommand = [];
        foreach ($counts as $count) {
            foreach ($count['by_command'] as $command => $n) {
                $byCommand[$command] = ($byCommand[$command] ?? 0) + $n;
            }
        }
        ksort($byCommand);

        return [
            'per_call_p50' => Stats::median(array_column($counts, 'total')),
            'per_call_max' => max(array_column($counts, 'total')),
            'by_command_per_call' => array_map(fn (int $n) => round($n / count($counts), 2), $byCommand),
        ];
    }
}
