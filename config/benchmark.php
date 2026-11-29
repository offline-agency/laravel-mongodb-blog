<?php

/*
| php artisan blog:benchmark
|
| Every target is a dedicated database whose name must match blog_bench[_suffix]. The command
| refuses to start (before connecting, seeding or dropping anything) when a name does not match,
| when two targets share a database, or when a target is the demo or the test database.
*/

return [

    'mongodb' => [
        'host' => env('BENCH_MONGO_HOST', env('MONGO_HOST', '127.0.0.1')),
        'port' => (int) env('BENCH_MONGO_PORT', env('MONGO_PORT', 27017)),
        // the blog models with laravel-mongo-auto-sync
        'autosync_database' => env('BENCH_MONGO_AUTOSYNC_DATABASE', 'blog_bench_autosync'),
        // the same documents, synchronised by hand
        'manual_database' => env('BENCH_MONGO_MANUAL_DATABASE', 'blog_bench_manual'),
    ],

    'mysql' => [
        'database' => env('BENCH_MYSQL_DATABASE', 'blog_bench'),
    ],

    'profiles' => [
        // a few seconds: CI gate on equivalence, integrity and a valid report
        'smoke' => [
            'articles' => 60,
            'scales' => [
                ['categories' => 6, 'links' => 2],
            ],
            'warmup' => 1,
            'samples' => 5,
        ],
        // the published measurement: category count varies with links fixed, then links vary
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
        ],
    ],

];
