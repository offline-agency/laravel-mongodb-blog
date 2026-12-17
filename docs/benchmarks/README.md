# Benchmark method

`php artisan blog:benchmark` runs the same blog operations, on the same generated data, against five implementations, checks after every sample that they agree, and writes a JSON report with a CSV, a markdown summary and an SVG chart next to it.

- [What is compared](#the-five-implementations)
- [Operations](#the-fourteen-operations)
- [Profiles](#profiles)
- [Data, seed and order](#data-seed-and-order)
- [What is timed](#what-is-timed-and-what-is-not)
- [Queued AutoSync](#queued-autosync-response-job-and-consistency)
- [Correctness checks](#correctness-checks)
- [Query plans, command counts, memory, storage](#query-plans-command-counts-memory-and-storage)
- [Durability](#durability)
- [Safety](#safety)
- [Reproduce a run](#reproduce-a-run)
- [Read the files](#read-the-files)
- [Published results (v4.6.0)](#published-results-v460)
- [Earlier results (v4.1.0)](#earlier-results-v410)
- [Historical results](#historical-results)

## The five implementations

| Report key | Short name | What it is |
|---|---|---|
| `mysql` | MySQL | Laravel query builder on normalised InnoDB tables: `articles` (unique `slug`, index `(publication_date, id)`), `categories` (unique `slug`), an `article_category` pivot (primary key `(article_id, category_id)`, index `(category_id, article_id)`, a `position` column that keeps the order the user gave the categories, `ON DELETE CASCADE`) and `comments`. Nothing is copied: reads join, a write touches one row or the pivot. |
| `mongodb_referenced` | MongoDB refs | mongodb/laravel-mongodb query builder, no package, no copies: an article holds `category_ids` (in the user's order), categories hold nothing. Reads resolve the references with a second query, as MySQL joins its pivot; writes touch one document. The cost of MongoDB itself, without denormalisation. |
| `mongodb_autosync` | AutoSync sync | The blog as it is: `App\Services\ArticleWriter` and the `Article` / `Category` models with laravel-mongo-auto-sync (`storeWithSync`, `updateWithSync`, `destroyWithSync`), `use_background_sync = false`. Each article embeds `MiniCategory` copies, each category embeds `MiniArticle` copies; the package writes the target copies inside the call. |
| `mongodb_autosync_queue` | AutoSync queue | The same code with `use_background_sync = true`: the call writes the article and queues one `SyncTargetJob` per relationship with targets on the laravel-mongodb queue driver (`jobs` collection of the same database); a worker process (`blog:benchmark-worker`, started by the command) writes the categories. |
| `mongodb_manual` | Manual copies | The same documents, copies and indexes as AutoSync, maintained by hand-written driver calls (`$push`, `$pull`, positional and `arrayFilters` updates, one `bulkWrite` for an import). The lower bound of what the copies cost. |

The three embedded implementations share their documents, indexes (`App\Support\BlogIndexes`, also created by the blog's migration) and read code (the `HomeController` queries through the Eloquent models): only the writes differ. `tests/Feature/Benchmark/BulkSeedShapeTest.php` checks that a bulk-seeded article and its copies have exactly the field names, order and types `storeWithSync()` writes. `mongodb_referenced` has the same indexes, with `category_ids` in place of `categories.slug.en`.

The package has no bulk API: an AutoSync import, bulk update and bulk delete call the sync method once per article, as an application using it does.

## The fourteen operations

| Operation (report key) | Input (from the workload) | MySQL | MongoDB refs | AutoSync (sync and queued) | Manual copies |
|---|---|---|---|---|---|
| Article detail (`read_article_detail`) | a slug of a stable article | article row + categories join | article + `find` of its categories | `Article::where('slug.en')->first()` | same as AutoSync |
| Article by primary key (`read_article_by_id`) | a stable article number | `find(id)` + categories join | `find(_id)` + categories | `Article::find(_id)` | same |
| Category page, first 10 (`read_category_page`) | a category slug | category row, pivot join (limit 11), the categories of the 10 articles | category, articles on `category_ids` (limit 11), their categories | category by slug + articles on `categories.slug.en`, `publication_date desc, autoincrement_id desc`, `simplePaginate(10)` | same |
| Date filter, page 3 (`read_filtered_page`) | a window of about 4 pages of articles | `whereBetween`, offset 20, limit 11, categories of the 10 | same on `publication_date`, categories in one query | `whereBetween` + `simplePaginate(10, page: 3)` | same |
| Article list, first 10 (`read_article_list`) | page 1 (the home page) | `orderByDesc(publication_date, id)`, limit 11, categories of the 10 | same on `publication_date`, categories in one query | `orderBy(publication_date desc, autoincrement_id desc)` + `simplePaginate(10)` | same |
| Category detail, all its articles (`read_category_detail`) | a category slug | category row + pivot join of every linked article, newest first | category + articles on `category_ids`, newest first | one read of the category document: its MiniArticle copies (`Category.articles`), sorted newest first in PHP | same |
| Create article (`create_article`) | a new article (number and slug assigned on write) | transaction: insert, slug update, pivot insert | counter, `insert` | `ArticleWriter::create()`: number counter, `storeWithSync` | counter, read categories, `insertOne`, one `updateMany $push` |
| Import a batch (`import_articles`) | `batch_size` articles with their slugs | transaction: one multi-row insert, ids by slug, pivot insert | counter, one `insertMany` | `ArticleWriter::create()` per article | counter, read categories, `insertMany`, one `bulkWrite` of `$push $each` |
| Rename article (`rename_article`) | a mutable article, new title and slug | one `UPDATE` | one `update` | `ArticleWriter::rename()`: partial `updateWithSync` | `updateOne` + `updateMany` with `arrayFilters` |
| Move to another category (`reassign_article`) | a mutable article, a linked category, an unlinked one | one pivot `UPDATE` | positional `$set` on `category_ids` | `ArticleWriter::update()` with one category swapped (the edit form) | read target, `findOneAndUpdate`, `$pull` + `$push` |
| Bulk reschedule (`bulk_update_articles`) | `bulk_size` mutable articles, a new date | one `UPDATE ... WHERE id IN` | one `update` with `whereIn` | partial `updateWithSync` per article (the copies carry the date) | `updateMany` articles + `updateMany` categories with `arrayFilters` |
| Rename category (`rename_category`) | a category, new name and description | one `UPDATE` | one `update` | partial `updateWithSync` on the category: every linked article gets the new `MiniCategory` | `findOneAndUpdate` on the category (returns the ids of its article copies) + `updateMany` of those articles by `_id` with `arrayFilters` |
| Delete article (`delete_article`) | a doomed article | one `DELETE` (pivot and comments cascade) | delete article + its comments | `ArticleWriter::delete()`: `destroyWithSync` | `findOneAndDelete`, `updateMany $pull`, comments `deleteMany` |
| Bulk delete (`bulk_delete_articles`) | `bulk_size` doomed articles | one `DELETE ... WHERE id IN` | `whereIn` delete + comments | `destroyWithSync` per article | read links, `deleteMany`, one `updateMany $pull`, comments |

What the edit form does before a move request (building the payload from the article as displayed) is done in `prepareReassign()`, outside the timed interval.

## Profiles

`--profile` picks a block of `config/benchmark.php`; `--repeat` overrides its repetitions.

| Profile | Articles | Scales (categories × links per article) | Articles per category | Warm-up + measured samples per operation and implementation | Bulk size | Import batch | Repetitions | Purpose |
|---|---:|---|---:|---:|---:|---:|---:|---|
| `ci` | 120 | 6 × 2 | 40 | 1 + 5 | 3 | 3 | 1 | seconds; the CI gate on equivalence, integrity, plans and a valid report |
| `smoke` | 1 000 | 20 × 2 | 100 | 10 + 100 | 5 | 10 | 5 | a quick local comparison |
| `medium` | 10 000 | 200 × 2 | 100 | 50 + 1 000 | 5 | 10 | 5 | |
| `large` | 100 000 | 2 000 × 2 | 100 | 100 + 5 000 | 5 | 10 | 5 | |
| `full` | 1 000 | 25 × 1, 100 × 1, 25 × 4, 100 × 4 | 40, 10, 160, 40 | 5 + 40 | 2 | 10 | 1 | the fan-out study: categories vary with the links fixed, then links vary |

`smoke`, `medium` and `large` keep about 100 article copies per category (categories = articles / 50, 2 links), so they isolate the effect of the collection size. The large profile needs `BENCH_MEMORY_LIMIT` (default `4G`).

## Data, seed and order

- **One generator.** `App\Benchmark\Fixtures` builds each scale's categories, articles and workload from `--seed` (default 42) with Mt19937, on a stream of its own per scale (`seed × 1 000 003 + categories × 101 + links`): the same seed and profile give the same data and inputs on any machine, whatever ran before. `tests/Unit/Benchmark/FixturesTest.php` checks it.
- **Articles.** A 5-word title, a 200-character excerpt, 2 000 characters of content, an author, an image from `public/images/blog`. Publication dates fall on 30-minute steps over the 100 days before 2026-11-01, so ties exist and the secondary sort key (the article number) matters. Every implementation receives the same numbers (`autoincrement_id`, the SQL primary key) and slugs.
- **Disjoint pools**, so the operations can run in any order: *stable* articles are only read (detail and primary-key reads always find what they ask for), *mutable* ones are renamed, moved and rescheduled (several times; the runner tracks their expected state), *doomed* ones are deleted once each, alone or in bulk. Moves are generated in order against the categories each article holds at that point.
- **Seeding** is outside the timed run: bulk `insertMany` for MongoDB (the documents `storeWithSync` writes), multi-row inserts and `ANALYZE TABLE` for MySQL. Each implementation drops and recreates its own database at the start of every repetition.
- **Order.** `App\Benchmark\Runner` shuffles the fourteen operations per repetition (Mt19937 seeded with `seed × 7919 + repetition`; the order is in `operation_order`). Inside an operation, sample *i* runs on every implementation before sample *i + 1*, in an implementation order shuffled per sample, so cache warm-up and background flushes spread evenly. `tests/Unit/Benchmark/RunnerTest.php` checks the interleaving and that the same seed gives the same order.
- **Warm-up.** The first `warmup` samples of every operation and implementation run and are verified like the others, and are not kept. They also absorb the reconnection when the shared `mongodb` connection switches database.
- **Repetitions.** Each repetition seeds again and runs everything again. Percentiles pool the samples of all repetitions; the p50 of each repetition is kept (`p50_by_repetition_ms`) to show how much runs differ.

## What is timed and what is not

Timed, with `hrtime()`, in the benchmark's PHP process: the single operation call, nothing else.

Not timed:

- `activate()` (pointing the shared connection and the package configuration at the implementation's database), `prepareReassign()` (the edit form), `startCounting()` / `takeCounts()`;
- `settle()`: waiting for the queued jobs of AutoSync queue (reported separately, below);
- the equivalence, state and integrity checks, `explain`, the storage statistics, seeding and setup.

Each sample also records the database commands of the call, the PHP peak heap growth during the call (`memory_reset_peak_usage()` before it), and, for the queued implementation, its jobs.

Latency figures in the report: p50 is the median; p95 and p99 are nearest-rank percentiles (rank ⌈p × n⌉ of the sorted sample); the standard deviation is the sample one (n − 1); operations per second are 1000 / mean, the throughput of one client issuing the operation back to back. `tests/Unit/Benchmark/StatsTest.php` checks them. **No threshold is applied to any timing**, in CI or elsewhere: timings depend on the machine.

## Queued AutoSync: response, job and consistency

Three different times, and only the first is a response time:

1. **Response** (`p50_ms`, …): the timed call, which writes the article and dispatches the jobs.
2. **Job** (`queued.job`): the run time of the jobs that call queued, measured in the worker around `handle()` (monotonic clock) and written by the worker into `benchmark_job_timings`.
3. **Consistency** (`queued.consistency`): from just before the call until the worker finished the last of its jobs (wall clock, `microtime`; both processes run on the same machine). Only then are the stored states checked, as for every other implementation. It includes the worker's poll interval on an empty queue (`BENCH_WORKER_SLEEP`, default 0.01 s) and the command's own poll (200 µs).

`jobs_per_call_p50` / `_max` count the `SyncTargetJob`s dispatched per call. A synchronous implementation is consistent when its call returns (its `consistency_ms` equals its latency). A job that fails, a worker that stops, or jobs still pending after `BENCH_QUEUE_TIMEOUT` (default 60 s) fail the run. After a run the queue database holds no pending job, failed job or unread timing (`tests/Feature/Benchmark/BenchmarkCommandTest.php`).

## Correctness checks

All of them run outside the timed interval; any failure stops the run with exit code 1 and no report is written.

1. **Equal reads.** Every read result must be identical to the first implementation's (MySQL): ids, titles, slugs, dates, category slugs and names, their order, and whether there is a next page. A read that returns nothing fails too.
2. **Expected state after every write.** For every article the write touched, on every implementation: existence, title, slug, publication date, the ordered list of categories, and the copies: each linked category holds exactly one up-to-date copy, no other category holds one. For a category rename: the new name, and no article holding a stale copy. In MySQL and MongoDB refs the copy checks are satisfied by construction.
3. **Integrity of the whole data set**, after seeding and after the run: no link to a missing document or row, no stale, duplicate or orphan copy, no dangling pivot row.
4. **Final pass.** Every article a write touched, and a seeded sample of 200 others, are checked once more on every implementation, and every category.
5. **Link order.** By default (`--link-order=strict`) the order of an article's categories is part of every comparison. `--link-order=unordered` accepts a read or state that differs only in that order and counts it per implementation (`link_order.order_only_differences`, and a "Link order" paragraph in the summary), so a release that loses the order can still be measured without hiding it. Any other difference still fails.

`tests/Unit/Benchmark/RunnerTest.php` runs the runner on in-memory implementations that disagree on purpose (a different read, a missing read, a copy not renamed, a copy left in the old category, a wrong value written, a category copy not renamed, a lost link order, broken integrity, a full scan) and expects each run to abort. `tests/Feature/Benchmark/AdapterIntegrityTest.php` breaks real documents and expects the integrity check to name each problem.

## Query plans, command counts, memory and storage

- **Plans.** Before the timed samples, each read of the first workload input is explained on every implementation: `explain` with `executionStats` for MongoDB (indexes of the winning plan, `COLLSCAN`, documents examined and returned), `EXPLAIN` for MySQL (keys, `type = ALL`, estimated rows). A plan that scans a whole collection or table fails the run. The report keeps the indexes and the examined count (`plans`).
- **Commands.** MongoDB: the driver's `CommandStartedEvent`s on the implementation's database (`find`, `insert`, `update`, `delete`, `findAndModify`, `aggregate`, `getMore`…; server monitoring is not a command). For AutoSync queue this includes the insert into `jobs`, not the worker's commands. MySQL: one per statement, plus `begin` / `commit` / `rollback`. The report gives the p50 and maximum per call and the average per call by command type.
- **Memory.** PHP peak heap growth during the call (p50 and maximum, KiB): the client-side cost, e.g. hydrating embedded copies.
- **Storage after the run.** MongoDB: `dbStats` `dataSize` and `indexSize` (uncompressed data size, not the compressed `storageSize` on disk). MySQL: `information_schema.TABLES` `data_length` and `index_length` after `ANALYZE TABLE` (InnoDB page-based estimates). Compare sizes within one engine; across engines they measure different things.

## Durability

The report records what each server ran with (`adapters.<name>`), and the summary prints it in the implementation rows.

Values measured in the pinned compose stack (mongo 8.0.40, mysql 8.4.13, default configuration):

- **MySQL 8.4.13**, InnoDB: `innodb_flush_log_at_trx_commit = 1` and `sync_binlog = 1` with `log_bin = ON`: every commit is written and flushed to the redo log and the binary log before it returns. `innodb_doublewrite = ON`, `innodb_flush_method = O_DIRECT`, `REPEATABLE-READ`, `innodb_buffer_pool_size` 128 MiB (the image default).
- **MongoDB 8.0.40**, WiredTiger, **standalone** (no replica set). `getDefaultRWConcern` is not supported on a standalone server, so the report says `not reported (getDefaultRWConcern unavailable)`; the client sets no write concern (`client_write_concern: none set`). A write is acknowledged by the one server once applied, without waiting for the journal, which WiredTiger flushes every 100 ms (`journalCommitInterval = 100`). On a replica set the implicit default would be `w: "majority"`; the report records `topology` and the server default when available.

So by default **durability is not equal**: a MySQL commit waits for an fsync, a MongoDB write does not, which flatters MongoDB writes. To compare like with like, run with **`--durability=journaled`** (or `BENCH_MONGO_JOURNAL=true`): every MongoDB connection of the run, the worker's included, gets `journal=true`, so each write waits for the journal (`j: true`), as a MySQL commit waits for the redo log. The report records `durability` and each implementation's `client_write_concern` (`{"j": true}`).

Both servers and PHP run on one machine in the reference setup: there is no network latency, which flatters designs with more round trips (each AutoSync round trip would pay it again over a network). Under Docker Desktop the servers' fsync goes through a virtual machine; compare implementations within a run, not absolute numbers across machines.

## Safety

The command validates every target before it connects, seeds or drops anything:

- every name (four MongoDB databases, one MySQL database) must match `blog_bench[_suffix]` (`/^blog_bench(_[a-z0-9]+)*$/`);
- the demo database (`MONGO_DATABASE`), `blog` and `blog_testing` are refused;
- the MongoDB targets must be four different databases.

Just before dropping, each implementation checks once more that its open connection points at the validated name. The worker refuses any database that is not a benchmark name or is the demo database. The command never drops or writes any other database, and leaves its own in place after the run for inspection. `tests/Unit/Benchmark/TargetsTest.php`, `tests/Feature/Benchmark/BenchmarkCommandTest.php` (with a sentinel database and the test database checked after a full run) and `tests/Feature/Benchmark/QueuedAutoSyncTest.php` cover the refusals.

Configuration (`.env`, see `.env.example`): `BENCH_MONGO_HOST`, `BENCH_MONGO_PORT`, `BENCH_MONGO_AUTOSYNC_DATABASE` (default `blog_bench_autosync`), `BENCH_MONGO_QUEUE_DATABASE` (`blog_bench_queue`), `BENCH_MONGO_MANUAL_DATABASE` (`blog_bench_manual`), `BENCH_MONGO_PLAIN_DATABASE` (`blog_bench_plain`), `BENCH_MONGO_JOURNAL` (`false`), `BENCH_MYSQL_HOST`, `BENCH_MYSQL_PORT`, `BENCH_MYSQL_DATABASE` (`blog_bench`), `BENCH_MYSQL_USERNAME`, `BENCH_MYSQL_PASSWORD`, `BENCH_WORKER_SLEEP` (0.01 s), `BENCH_QUEUE_TIMEOUT` (60 s), `BENCH_MEMORY_LIMIT` (`4G`), `BENCH_HOST_DESCRIPTION`.

## Reproduce a run

The pinned versions: `compose.yaml` runs `mongo:8.0.40` and `mysql:8.4.13`, the `Dockerfile` builds on `php:8.6.0-cli` (assets on `node:24.24.0-alpine`); the CI services use the same database images. `composer.lock` pins the PHP packages; each report records the PHP, ext-mongodb and package versions with their commit references, and the blog commit (marked when the tree had uncommitted changes).

1. Start the databases (empty volumes give the default configuration measured above):

   ```bash
   docker compose --profile benchmark up -d mongo mysql
   ```

2. Run the benchmark, either with PHP on the host (`.env` from `.env.example`, `BENCH_*_HOST=127.0.0.1`):

   ```bash
   BENCH_HOST_DESCRIPTION="Apple M4 Pro, 14 cores, 24 GB, macOS 15.4.1" \
     php artisan blog:benchmark --profile=medium --seed=42 --output=storage/benchmarks/medium.json
   ```

   or in the pinned PHP image, writing the files to the host:

   ```bash
   docker compose --profile benchmark run --rm \
     -e BENCH_HOST_DESCRIPTION="Apple M4 Pro, 14 cores, 24 GB, macOS 15.4.1" \
     -v "$PWD/storage/benchmarks:/var/www/html/storage/benchmarks" \
     app php artisan blog:benchmark --profile=medium --seed=42 --output=storage/benchmarks/medium.json
   ```

   The container runs as `www-data` (uid 33): on a Linux host, make `storage/benchmarks` writable for it first. Its entrypoint installs the demo into the demo database (`blog`) before the command runs; the benchmark only touches its `blog_bench*` databases.

   Add `--durability=journaled` for the journaled comparison, `--repeat=N` to change the repetitions. The command line the report was made with is in its `command` field. PHP inside a container only sees the virtual machine, so declare the real machine with `BENCH_HOST_DESCRIPTION`. Run on an idle machine, without Xdebug (the report records OPcache and Xdebug).

3. Rebuild the tables and the chart from a JSON report alone (a published one, or after changing the renderers):

   ```bash
   php artisan blog:benchmark-report storage/benchmarks/medium.json --output=/tmp/rebuilt
   ```

   It writes `medium.csv`, `medium.md` and `medium.svg` (next to the JSON without `--output`) and refuses anything that is not a schema-2 report. The files are byte for byte the ones the run wrote: the CI job compares them with `cmp`.

`storage/benchmarks/` is ignored by git; copy a report into `docs/benchmarks/` to publish it, with its four files.

In CI, the `Benchmark smoke` job runs `--profile=ci --seed=42` on every push and pull request, checks with `jq` that the report has schema 2, status `passed`, 0 errors and 0 timeouts, the five implementations, the fourteen operations and no full scan, rebuilds the files with `blog:benchmark-report`, and uploads the JSON, CSV, markdown and SVG as the `benchmark-ci` artifact. It checks no timing.

## Read the files

A run writes four files with the same base name.

- **`<name>.json`** (schema 2), every number:
  - top level: `schema`, `profile`, `seed`, `generated_at`, `duration_s`, `status`, `errors`, `timeouts`, `command`, `durability`, `link_order`;
  - `environment`: PHP, ext-mongodb, OPcache, Xdebug, memory limit, `packages` (version and commit reference), `blog_commit`, `hardware` (what PHP sees), `host` (`BENCH_HOST_DESCRIPTION`), `parameters` (articles, scales, warm-up, samples, bulk and batch size, repetitions, worker poll, queue timeout);
  - `adapters.<name>`: description, server version, durability settings, database, indexes;
  - `scales[]`: size, `repetitions`, `operation_order` per repetition, `operations.<operation>.<implementation>` (`samples`, `p50_ms`, `p95_ms`, `p99_ms`, `mean_ms`, `stddev_ms`, `min_ms`, `max_ms`, `total_ms`, `ops_per_s`, `p50_by_repetition_ms`, `memory`, `db_commands`, and `queued` for the queued writes), `plans`, `storage_after_run`, `link_order`.
- **`<name>.csv`**: one row per scale, operation and implementation, with the columns of `App\Benchmark\Report::CSV_COLUMNS`; the queued columns are empty for reads and synchronous implementations.
- **`<name>.md`**: the summary: environment, then per scale the p50 with the range of the repetitions and the commands per call, p95 / p99, mean ± standard deviation and operations per second, the queued response / job / consistency table, the differences of the p50 between neighbouring implementations (AutoSync − manual copies: the package; manual copies − MongoDB refs: maintaining the copies; MongoDB refs − MySQL: the database), memory, sizes, query plans, and the commands per call by type.
- **`<name>.svg`**: per scale and operation, a dot at each implementation's p50 with a line to its p95, on a logarithmic millisecond axis; a hollow triangle at the queued implementation's p50 time to consistency. Each implementation has its own colour and marker shape; hovering a mark shows its values. Numbers are written with a dot whatever the locale (`tests/Unit/Benchmark/ChartsTest.php`).

Compare implementations within one run. The differences that do not depend on the machine are the command counts, the plans and the sizes; timings are relative.

## Published results (v4.6.0)

[`v4.6.0/`](v4.6.0/) holds the official reports (JSON, CSV, markdown, SVG of each profile) and their checksums (`cd docs/benchmarks/v4.6.0 && shasum -a 256 -c SHA256SUMS`).

Run [49933590657](https://github.com/offline-agency/laravel-mongodb-blog/actions/runs/49933590657) of the `Benchmark (official)` workflow ([`benchmark-official.yml`](../../.github/workflows/benchmark-official.yml)), on **2026-12-16/17**: blog commit `eb0087b`, laravel-mongo-auto-sync **v4.6.0** (`0ffffd2`), PHP 8.5.13 with ext-mongodb 2.5.10 (OPcache off), MongoDB 8.0.40 (standalone) and MySQL 8.4.13 as service containers, `--seed=42`, links checked **strictly** (order included). Each profile ran on its own GitHub-hosted `ubuntu-latest` runner (4 vCPU, 15.6 GB, shared virtual machine) with a different CPU: compare implementations within one file, never absolute times across files or across runs.

| Report | Articles / categories / links per article | Warm-up + samples × repetitions | Durability | CPU of the runner | Duration |
|---|---|---|---|---|---|
| [`smoke.json`](v4.6.0/smoke.md) | 1000/20/2 | 10 + 100 × 5 | default | Intel Xeon Platinum 8573C | 742 s |
| [`smoke-journaled.json`](v4.6.0/smoke-journaled.md) | 1000/20/2 | 10 + 100 × 5 | journaled | Intel Xeon Platinum 8573C | 789 s |
| [`full.json`](v4.6.0/full.md) | 1000/25/1, 1000/100/1, 1000/25/4, 1000/100/4 | 5 + 40 × 1 | default | Intel Xeon 6975P-C | 179 s |
| [`medium.json`](v4.6.0/medium.md) | 10000/200/2 | 50 + 1000 × 5 | default | AMD EPYC 9V74 | 7284 s |
| [`large.json`](v4.6.0/large.md) | 100000/2000/2 | 100 + 5000 × 1 | default | AMD EPYC 9V45 | 6176 s |

All five passed with 0 errors, 0 timeouts and 0 order-only differences: every sample of every implementation returned the same results, with the categories of every article in the order the user gave them.

p50 in milliseconds (database commands per call), **large** (100,000 articles, 2,000 categories, 2 links per article):

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.78 (2) | 0.68 (2) | 0.34 (1) | 0.33 (1) | 0.34 (1) |
| Article by primary key | 0.74 (2) | 0.64 (2) | 0.31 (1) | 0.31 (1) | 0.31 (1) |
| Category page, first 10 | 15.18 (3) | 1.26 (3) | 0.83 (2) | 0.83 (2) | 0.84 (2) |
| Date filter, page 3 | 5.07 (2) | 1.08 (2) | 0.64 (1) | 0.64 (1) | 0.65 (1) |
| Article list, first 10 | 0.69 (2) | 0.98 (2) | 0.54 (1) | 0.54 (1) | 0.55 (1) |
| Category detail, all its articles | 21.86 (2) | 2.92 (3) | 2.08 (1) | 2.08 (1) | 2.10 (1) |
| Create article | 2.16 (5) | 0.76 (2) | 15.59 (9) | 6.95 (7) | 2.25 (4) |
| Import a batch | 3.09 (5) | 1.45 (2) | 140.80 (90) | 70.02 (70) | 10.64 (4) |
| Rename article | 1.54 (1) | 0.47 (1) | 13.13 (7) | 3.01 (5) | 1.45 (2) |
| Move to another category | 1.43 (1) | 0.59 (1) | 24.04 (12) | 8.87 (8) | 2.38 (4) |
| Bulk reschedule | 2.17 (1) | 0.77 (1) | 62.22 (30) | 10.89 (20) | 1.66 (2) |
| Rename category | 1.30 (1) | 0.46 (1) | 23.98 (6) | 7.82 (4) | 3.67 (2) |
| Delete article | 1.39 (1) | 0.71 (2) | 12.10 (8) | 2.43 (5) | 1.96 (3) |
| Bulk delete | 2.25 (1) | 1.06 (2) | 52.86 (40) | 10.76 (25) | 5.27 (4) |

The same at **medium** (10,000 articles, 200 categories, 2 links per article, 5 repetitions):

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.75 (2) | 0.81 (2) | 0.41 (1) | 0.41 (1) | 0.41 (1) |
| Article by primary key | 0.75 (2) | 0.80 (2) | 0.40 (1) | 0.40 (1) | 0.40 (1) |
| Category page, first 10 | 1.77 (3) | 1.32 (3) | 0.89 (2) | 0.89 (2) | 0.90 (2) |
| Date filter, page 3 | 1.03 (2) | 1.29 (2) | 0.77 (1) | 0.77 (1) | 0.78 (1) |
| Article list, first 10 | 0.88 (2) | 1.20 (2) | 0.69 (1) | 0.68 (1) | 0.69 (1) |
| Category detail, all its articles | 1.22 (2) | 2.99 (2) | 2.35 (1) | 2.34 (1) | 2.36 (1) |
| Create article | 2.31 (5) | 0.84 (2) | 20.43 (9) | 9.06 (7) | 2.84 (4) |
| Import a batch | 3.30 (5) | 1.57 (2) | 204.12 (90) | 94.41 (70) | 14.76 (4) |
| Rename article | 1.29 (1) | 0.47 (1) | 15.31 (7) | 3.27 (5) | 1.73 (2) |
| Move to another category | 1.18 (1) | 0.56 (1) | 25.60 (12) | 9.25 (8) | 2.69 (4) |
| Bulk reschedule | 1.47 (1) | 0.79 (1) | 89.46 (30) | 12.59 (20) | 3.77 (2) |
| Rename category | 1.22 (1) | 0.45 (1) | 31.51 (7) | 10.07 (4) | 4.51 (2) |
| Delete article | 1.19 (1) | 0.78 (2) | 14.29 (8) | 2.68 (5) | 2.36 (3) |
| Bulk delete | 1.44 (1) | 1.04 (2) | 58.80 (40) | 12.11 (25) | 5.81 (4) |

**Compared with 4.1.0** (command counts only, which do not depend on the machine): reads are unchanged. A synchronous AutoSync write takes one or two more commands (create 8 → 9, rename 6 → 7, move 11 → 12, category rename 5 → 6, delete 6 → 8, import of 10 80 → 90, bulk reschedule 25 → 30, bulk delete 30 → 40): it reads the revision of the saved source and writes the stamp of each copy (stale-write protection, 4.2.0). The queued writes issue the same number of commands as on 4.1.0. Times of the two runs come from different machines and are not compared.

## Earlier results (v4.1.0)

The first official run, on laravel-mongo-auto-sync 4.1.0. Superseded by the [v4.6.0 results](#published-results-v460); kept as the record of 4.1.0, whose `EmbedsMany` copies could move to the end of a list (hence `--link-order=unordered`).

[`v4.1.0/`](v4.1.0/) holds the official reports (JSON, CSV, markdown, SVG of each profile) and their checksums (`cd docs/benchmarks/v4.1.0 && shasum -a 256 -c SHA256SUMS`).

Run [49477408135](https://github.com/offline-agency/laravel-mongodb-blog/actions/runs/49477408135) of the `Benchmark (official)` workflow ([`benchmark-official.yml`](../../.github/workflows/benchmark-official.yml)), on **2026-12-15**: blog commit `1952c56`, laravel-mongo-auto-sync **v4.1.0** (`917b8a1`), laravel/framework v13.46.0, mongodb/laravel-mongodb 5.13.1, PHP 8.5.13 with ext-mongodb 2.5.10 (OPcache off), MongoDB 8.0.40 (standalone) and MySQL 8.4.13 as service containers, `--seed=42 --link-order=unordered`. Each profile ran on its own GitHub-hosted `ubuntu-latest` runner (4 vCPU, 15.6 GB, shared virtual machine), and the runners had different CPUs: compare implementations within one file, never absolute times across files.

| Report | Articles / categories / links per article | Warm-up + samples × repetitions | Durability | CPU of the runner | Duration |
|---|---|---|---|---|---|
| [`smoke.json`](v4.1.0/smoke.md) | 1000/20/2 | 10 + 100 × 5 | default | Intel Xeon 6975P-C | 500 s |
| [`smoke-journaled.json`](v4.1.0/smoke-journaled.md) | 1000/20/2 | 10 + 100 × 5 | journaled | AMD EPYC 9V45 | 427 s |
| [`full.json`](v4.1.0/full.md) | 1000/25/1, 1000/100/1, 1000/25/4, 1000/100/4 | 5 + 40 × 1 | default | AMD EPYC 9V74 | 179 s |
| [`medium.json`](v4.1.0/medium.md) | 10000/200/2 | 50 + 1000 × 5 | default | AMD EPYC 9V74 | 5712 s |
| [`large.json`](v4.1.0/large.md) | 100000/2000/2 | 100 + 5000 × 1 | default | Intel Xeon 6975P-C | 5389 s |

All five passed with 0 errors and 0 timeouts: every sample of every implementation returned the same results and left consistent links.

p50 in milliseconds (database commands per call), **large** (100,000 articles, 2,000 categories, 2 links per article):

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.77 (2) | 0.83 (2) | 0.39 (1) | 0.40 (1) | 0.43 (1) |
| Article by primary key | 0.78 (2) | 0.83 (2) | 0.38 (1) | 0.39 (1) | 0.41 (1) |
| Category page, first 10 | 10.86 (3) | 1.30 (3) | 0.91 (2) | 0.90 (2) | 0.96 (2) |
| Date filter, page 3 | 3.88 (2) | 1.43 (2) | 0.83 (1) | 0.82 (1) | 0.85 (1) |
| Article list, first 10 | 0.83 (2) | 1.28 (2) | 0.68 (1) | 0.69 (1) | 0.73 (1) |
| Category detail, all its articles | 15.27 (2) | 3.74 (3) | 2.56 (1) | 2.57 (1) | 2.62 (1) |
| Create article | 1.76 (5) | 0.81 (2) | 11.97 (8) | 6.69 (7) | 2.65 (4) |
| Import a batch | 2.87 (5) | 1.63 (2) | 125.76 (80) | 79.46 (70) | 16.00 (4) |
| Rename article | 0.97 (1) | 0.46 (1) | 9.15 (6) | 3.13 (5) | 1.73 (2) |
| Move to another category | 0.94 (1) | 0.58 (1) | 16.68 (11) | 7.83 (8) | 2.75 (4) |
| Bulk reschedule | 1.75 (1) | 0.90 (1) | 52.48 (25) | 14.20 (20) | 2.45 (2) |
| Rename category | 0.99 (1) | 0.45 (1) | 19.85 (5) | 7.65 (4) | 4.31 (2) |
| Delete article | 0.89 (1) | 0.75 (2) | 7.14 (6) | 2.36 (5) | 2.31 (3) |
| Bulk delete | 1.76 (1) | 1.18 (2) | 33.37 (30) | 12.33 (25) | 7.07 (4) |

The same at **medium** (10,000 articles, 200 categories, 2 links per article, 5 repetitions):

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.81 (2) | 0.84 (2) | 0.42 (1) | 0.42 (1) | 0.42 (1) |
| Article by primary key | 0.79 (2) | 0.81 (2) | 0.40 (1) | 0.40 (1) | 0.40 (1) |
| Category page, first 10 | 1.81 (3) | 1.33 (3) | 0.90 (2) | 0.89 (2) | 0.91 (2) |
| Date filter, page 3 | 1.03 (2) | 1.28 (2) | 0.77 (1) | 0.76 (1) | 0.77 (1) |
| Article list, first 10 | 0.88 (2) | 1.20 (2) | 0.68 (1) | 0.68 (1) | 0.69 (1) |
| Category detail, all its articles | 1.25 (2) | 3.06 (2) | 2.37 (1) | 2.36 (1) | 2.37 (1) |
| Create article | 2.43 (5) | 0.87 (2) | 15.82 (8) | 8.76 (7) | 2.84 (4) |
| Import a batch | 3.31 (5) | 1.55 (2) | 136.73 (80) | 87.44 (70) | 14.43 (4) |
| Rename article | 1.36 (1) | 0.49 (1) | 11.48 (6) | 3.48 (5) | 1.78 (2) |
| Move to another category | 1.22 (1) | 0.58 (1) | 18.91 (11) | 9.20 (8) | 2.71 (4) |
| Bulk reschedule | 1.50 (1) | 0.79 (1) | 53.76 (25) | 13.16 (20) | 3.76 (2) |
| Rename category | 1.22 (1) | 0.44 (1) | 24.86 (6) | 9.85 (4) | 4.45 (2) |
| Delete article | 1.23 (1) | 0.79 (2) | 9.22 (6) | 2.67 (5) | 2.39 (3) |
| Bulk delete | 1.46 (1) | 1.05 (2) | 33.23 (30) | 12.06 (25) | 5.78 (4) |

The command counts and the query plans do not depend on the machine; the times do. The large profile ran one repetition (the medium profile's repetitions agree within the ranges shown in [`medium.md`](v4.1.0/medium.md)).

## Historical results

[blog-benchmark-full.md](blog-benchmark-full.md) and [blog-benchmark-full.json](blog-benchmark-full.json) are **historical**: the full profile run of **2026-11-29** with the earlier harness (three implementations, `mongodb_autosync`, `mongodb_manual`, `mysql`, and six operations), measuring laravel-mongo-auto-sync **`dev-develop` at commit 2f7ce7a**, on PHP 8.6.0, MongoDB 8.0.38 and MySQL 8.4.13 on an Apple M4 Pro. They are **not results of laravel-mongo-auto-sync v4.1** and not comparable with reports of this harness (different operations, checks and durability reporting). They are kept unchanged as the record of that run.
