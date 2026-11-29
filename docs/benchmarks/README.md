# Benchmark method

`php artisan blog:benchmark` compares three implementations of the same blog on the same generated data:

- **`mongodb_autosync`**: the blog as it is. `ArticleWriter` calls `storeWithSync`, `updateWithSync` and `destroyWithSync`.
- **`mongodb_manual`**: the same documents, synchronised with hand-written driver calls.
- **`mysql`**: normalised tables with an indexed pivot.

Results:

- [blog-benchmark-full.md](blog-benchmark-full.md): the summary of the committed run;
- [blog-benchmark-full.json](blog-benchmark-full.json): every number, the versions, the server settings and the commit.

## Data and workload

- **Generation.** One seeded generator (`App\Benchmark\Fixtures`, Mt19937) builds each scale's data and workload. The same `--seed` gives the same run on any machine.
- **Articles.** 1000 per scale: a 5-word title, 200-character excerpt, 2000-character content, an author and an image. Publication dates fall on 30-minute steps, so ties exist and the secondary sort key (article number) matters.
- **Scales** (full profile). Category count varies with the links fixed, then links vary with categories fixed:

  | Categories | Links per article | Articles per category |
  |---:|---:|---:|
  | 25 | 1 | 40 |
  | 100 | 1 | 10 |
  | 25 | 4 | 160 |
  | 100 | 4 | 40 |

- **Seeding.** Bulk `insertMany` for MongoDB and bulk inserts for MySQL. `tests/Feature/Benchmark/BulkSeedShapeTest.php` checks that a bulk-seeded article, with its copies, has exactly the field names, order and types `storeWithSync()` writes. Both MongoDB databases have the same indexes (`App\Support\BlogIndexes`, also created by the blog's migration).
- **MySQL schema.** `articles` (unique `slug`, index on `(publication_date, id)`), `categories` (unique `slug`), `article_category` (primary key `(article_id, category_id)`, index `(category_id, article_id)`, a `position` column that keeps the category order, `ON DELETE CASCADE`) and `comments`.
- **Rename, move and delete targets.** These use disjoint articles, so every operation starts from seeded data.

## Operations

| Operation | AutoSync | Manual MongoDB | MySQL |
|---|---|---|---|
| Article detail | `Article::where('slug.en')->first()` | same | article row + categories join |
| Category page, first 10 | category by slug + articles on `categories.slug.en`, `publication_date desc, autoincrement_id desc`, `simplePaginate(10)` | same | category row + pivot join (limit 11) + the categories of the 10 articles |
| Create | `ArticleWriter::create()`: number counter, `storeWithSync` | counter, read categories, insert, one `updateMany $push` | transaction: insert, slug update, pivot insert |
| Rename | `ArticleWriter::rename()`: partial `updateWithSync` | `updateOne` + `updateMany` with `arrayFilters` | one `UPDATE` |
| Move to another category | `ArticleWriter::update()` with one category swapped (the edit form) | read target, `findOneAndUpdate` on the article, `$pull` + `$push` | one pivot `UPDATE` |
| Delete | `ArticleWriter::delete()`: `destroyWithSync` | `findOneAndDelete` + `updateMany $pull` + comments `deleteMany` | one `DELETE` (cascade) |

What the edit form does before the request is outside the timed interval: building the payload from the article as displayed.

## Measurement

- **Timing.** `hrtime()` around the single operation call, in PHP, in the same process for all three implementations. Each scale runs 5 warm-up and 40 measured samples per operation and implementation.
- **Interleaving.** Sample *i* runs on every implementation before sample *i + 1*, starting from a different one each time, so slow drift spreads evenly.
- **p50 and p95.** p50 is the median. p95 is the nearest-rank percentile: rank ⌈0.95 × n⌉ of the sorted sample. With 40 samples that is the 38th value. `tests/Unit/Benchmark/StatsTest.php` checks both.
- **Commands.**
  - MongoDB: driver `CommandStartedEvent`s on the benchmark database (`find`, `update`, `insert`, `delete`, `findAndModify`, `aggregate`…). Server monitoring is not included.
  - MySQL: one per statement, plus `BEGIN`/`COMMIT`.

## Correctness checks

These run outside the timed interval. Any failure stops the run with a non-zero exit code, and no report is written.

1. Read results must be identical across the three implementations: ids, titles, category slugs and names, order, and whether there is a next page.
2. After each write, every implementation must hold the expected article: existence, title, slug and the ordered list of categories. Each linked category must hold exactly one up-to-date copy, and no other category may hold one. In MySQL the second check is satisfied by construction.
3. Integrity of the whole data set, after seeding and after the run: no missing target, no stale or duplicate copy, no orphan copy, no dangling pivot row.
4. At the end, every article of the scale is compared once more on every implementation.

`tests/Unit/Benchmark/RunnerTest.php` feeds the runner implementations that disagree on purpose (a different read, a copy not renamed, a copy left behind) and expects the run to fail. The CI job `Benchmark smoke` runs the smoke profile on every push and pull request.

## Safety

The command validates every target before it connects:

- names must match `blog_bench[_suffix]`;
- the demo database (`MONGO_DATABASE`), `blog` and `blog_testing` are refused;
- the two MongoDB targets must be different databases.

Just before dropping, it checks once more that the open connection points at the validated name. `tests/Unit/Benchmark/TargetsTest.php` and `tests/Feature/Benchmark/BenchmarkCommandTest.php` cover the refusals.

## Reading the results

The numbers below come from the committed run (seed 42, commit 251101a). The range in brackets spans three repeated runs on the same machine.

**Reads favour the embedded model.** The article page needs one query in MongoDB and two in MySQL. MongoDB is about twice as fast at every scale (p50 0.6–0.8 ms against 1.5–1.8 ms). The category page is closer. It reads the category document too, and at 25 categories × 4 links each category embeds 160 article copies, content included. Then MySQL wins (3.0 ms against 6.1–6.3 ms).

**Write cost grows with links and with the size of the target documents.**

| | AutoSync | Manual MongoDB | MySQL |
|---|---|---|---|
| Round trips for a move, 1 link → 4 links | 18 → 39 | always 4 | always 1 |
| Move at 100 categories, 1 link → 4 links | 12.2 → 40.5 ms [8.5–12.8 → 36.9–40.5] | 1.9 → 2.1 ms | 1.7 → 1.6 ms |
| Move at 25 categories × 4 links | 99.3 ms [88.8–99.3] | 3.2 ms | 1.7 ms |

- **AutoSync.** The package reads each target category in full and updates it with up to three atomic operations (`$pull`, `$push`, `$set`). The writer adds one fresh read of the article, and one read of its comments on a full update. With the same 39 round trips, the move costs 99 ms at 25 categories × 4 links but 40 ms at 100 × 4: the category documents are four times larger.
- **Manual MongoDB.** The hand-written code reaches the same documents in a constant 2–4 round trips (positional and `arrayFilters` updates on all targets at once).
- **MySQL.** It changes one row.

**Trade-off.**

- **What you gain.** Embedding both directions turns every page of the blog into a single-collection read.
- **What you pay.** Every write pays once per linked document. With AutoSync 4.0 (`develop`, 2f7ce7a), each additional link adds roughly 3 ms (delete) to 9 ms (move) at 100 categories. Targeted hand-written updates add under 0.2 ms per link.
- **Mitigations.**
  - Keep the copies small: `MiniArticle` currently copies the full `content`, which no category page displays.
  - Move target writes off the request with `MONGO_AUTO_SYNC_BACKGROUND_SYNC=true`.
  - Write the hot paths by hand where the link count is high.

## Caveats

- **Durability is not equal.** MySQL runs with `innodb_flush_log_at_trx_commit=1` and `sync_binlog=1`: every commit is flushed to disk. MongoDB runs as a standalone server with the implicit default write concern, and writes are acknowledged before the journal flush. The comparison flatters MongoDB writes.
- **One machine.** Both servers run in Docker on the same laptop as PHP: an Apple M4 Pro, 14 cores, 24 GB, macOS 15.4. There is no network latency, which flatters designs with more round trips. Over a network, each AutoSync round trip costs the network latency again.
- **Run-to-run variation.** The laptop was not idle (load average 17–24, mostly Spotlight indexing). Three repeated runs differed by up to 50% in absolute times, while the ratios between implementations and the round-trip counts stayed the same. A first run under heavier load was 3–5× slower across all three implementations, so it was discarded. Compare implementations within one run, not across machines or runs.
- **No opcode cache.** PHP 8.6.0 CLI without OPcache or Xdebug. The framework overhead is the same for the two MongoDB implementations, since the manual reads also go through Eloquent.
- **Version measured.** The package under test is the `develop` branch of laravel-mongo-auto-sync (commit 2f7ce7a). Its target writes are atomic and use `whereIn`. Older releases behaved differently.
