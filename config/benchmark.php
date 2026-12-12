<?php

/*
| php artisan blog:benchmark
|
| Every target is a dedicated database whose name must match blog_bench[_suffix]. The command
| refuses to start (before connecting, seeding or dropping anything) when a name does not match,
| when two targets share a database, or when a target is the demo or the test database.
|
| Profiles (articles, categories, links per article, warm-up and measured samples per operation):
| - ci: a few seconds, the CI gate on equivalence, integrity and a valid report;
| - smoke / medium / large: 1 000 / 10 000 / 100 000 articles with 100 / 1 000 / 5 000 measured
|   samples. Each category holds about 100 article copies at every size (categories = articles / 50,
|   2 links per article), so the three profiles isolate the effect of the collection size;
| - full: the fan-out study at 1 000 articles (25 or 100 categories, 1 or 4 links per article).
*/

return [

    'mongodb' => [
        'host' => env('BENCH_MONGO_HOST', env('MONGO_HOST', '127.0.0.1')),
        'port' => (int) env('BENCH_MONGO_PORT', env('MONGO_PORT', 27017)),
        // true: every MongoDB write waits for the journal (j: true), as MySQL's default innodb_flush_log_at_trx_commit=1
        // waits for the redo log; blog:benchmark --durability=journaled sets it for one run
        'journal' => (bool) env('BENCH_MONGO_JOURNAL', false),
        // the blog models with laravel-mongo-auto-sync, synchronous
        'autosync_database' => env('BENCH_MONGO_AUTOSYNC_DATABASE', 'blog_bench_autosync'),
        // the blog models with laravel-mongo-auto-sync, background sync on a queue
        'queue_database' => env('BENCH_MONGO_QUEUE_DATABASE', 'blog_bench_queue'),
        // the same documents, synchronised by hand
        'manual_database' => env('BENCH_MONGO_MANUAL_DATABASE', 'blog_bench_manual'),
        // laravel-mongodb without the package: references, no copies
        'plain_database' => env('BENCH_MONGO_PLAIN_DATABASE', 'blog_bench_plain'),
    ],

    'mysql' => [
        'database' => env('BENCH_MYSQL_DATABASE', 'blog_bench'),
    ],

    'queue' => [
        // seconds between two polls of an empty queue by the worker
        'worker_sleep' => (float) env('BENCH_WORKER_SLEEP', 0.01),
        // a queued write that is not consistent after this many seconds fails the run
        'timeout' => (float) env('BENCH_QUEUE_TIMEOUT', 60),
    ],

    // the machine behind Docker, recorded in the report: "Apple M4 Pro, 14 cores, 24 GB, macOS 15.4.1"
    'host_description' => env('BENCH_HOST_DESCRIPTION'),

    // the commit of this repository, recorded when git cannot read it (a worktree mounted in a container)
    'blog_commit' => env('BENCH_BLOG_COMMIT'),

    // the data set of the large profile does not fit in PHP's default 128 MB
    'memory_limit' => env('BENCH_MEMORY_LIMIT', '4G'),

    'profiles' => [
        'ci' => [
            'articles' => 120,
            'scales' => [['categories' => 6, 'links' => 2]],
            'warmup' => 1,
            'samples' => 5,
            'bulk_size' => 3,
            'batch_size' => 3,
            'repeat' => 1,
        ],
        'smoke' => [
            'articles' => 1000,
            'scales' => [['categories' => 20, 'links' => 2]],
            'warmup' => 10,
            'samples' => 100,
            'bulk_size' => 5,
            'batch_size' => 10,
            'repeat' => 5,
        ],
        'medium' => [
            'articles' => 10000,
            'scales' => [['categories' => 200, 'links' => 2]],
            'warmup' => 50,
            'samples' => 1000,
            'bulk_size' => 5,
            'batch_size' => 10,
            'repeat' => 5,
        ],
        'large' => [
            'articles' => 100000,
            'scales' => [['categories' => 2000, 'links' => 2]],
            'warmup' => 100,
            'samples' => 5000,
            'bulk_size' => 5,
            'batch_size' => 10,
            'repeat' => 5,
        ],
        'full' => [
            'articles' => 1000,
            'scales' => [
                ['categories' => 25, 'links' => 1],
                ['categories' => 100, 'links' => 1],
                ['categories' => 25, 'links' => 4],
                ['categories' => 100, 'links' => 4],
            ],
            'warmup' => 5,
            'samples' => 40,
            'bulk_size' => 2,
            'batch_size' => 10,
            'repeat' => 1,
        ],
    ],

];
