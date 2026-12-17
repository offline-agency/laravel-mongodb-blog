# Laravel MongoDB Blog

[![Laravel](https://github.com/offline-agency/laravel-mongodb-blog/actions/workflows/laravel.yml/badge.svg)](https://github.com/offline-agency/laravel-mongodb-blog/actions/workflows/laravel.yml)
[![Release](https://img.shields.io/github/v/release/offline-agency/laravel-mongodb-blog?sort=semver)](https://github.com/offline-agency/laravel-mongodb-blog/releases)
![PHP](https://img.shields.io/badge/PHP-8.4%20%7C%208.5%20%7C%208.6-777bb4)
![Laravel](https://img.shields.io/badge/Laravel-13-ff2d20)
![MongoDB](https://img.shields.io/badge/MongoDB-8.0-47a248)
[![Coverage](https://img.shields.io/badge/coverage-100%25-brightgreen)](#testing)
[![Docker](https://img.shields.io/badge/docker-one%20command-2496ed?logo=docker&logoColor=white)](#with-docker-one-command)
[![License](https://img.shields.io/badge/license-MIT-blue)](LICENSE.md)

A blog built with Laravel 13, MongoDB and [laravel-mongo-auto-sync](https://github.com/offline-agency/laravel-mongo-auto-sync) 4.0. Each article embeds a copy of its categories, and each category embeds a copy of its articles. The package keeps both copies consistent on every create, update and delete.

Clone it, run it, inspect the stored documents from the admin, and benchmark the same blog against hand-written MongoDB code and MySQL.

## Contents

- [Requirements](#requirements)
- [Quick start](#quick-start) (one command with Docker)
- [Walkthrough: one link, two documents](#walkthrough-one-link-two-documents)
- [Every relationship type](#every-relationship-type)
- [AutoSync 4.0 features in the demo](#autosync-40-features-in-the-demo)
- [Benchmark](#benchmark)
- [Testing](#testing)
- [How do I...?](#how-do-i)
- [Troubleshooting](#troubleshooting)
- [Documentation](#documentation)
- [Releases](#releases)
- [Screenshots](#screenshots)

## Requirements

| Requirement | Version |
|---|---|
| PHP | 8.4, 8.5 or 8.6 with `ext-mongodb` (`pdo_mysql` for the benchmark only) |
| [Laravel](https://laravel.com) | 13 |
| MongoDB | 8.0 (standalone is enough) |
| Node.js | 20 or later, to build the front end (Vite, Bootstrap 5.3, Livewire 4) |
| MySQL | 8.4, only for `blog:benchmark` |

With Docker you need none of these: the image brings PHP 8.6 with its extensions and the built front end, and `compose.yaml` adds MongoDB and MySQL.

`offline-agency/laravel-mongo-auto-sync` is installed from Packagist (`^4.6`). Version 4.6 needs `ext-mongodb` 2.5.10 or later and Laravel 13.46 or later.

## Quick start

### With Docker: one command

```bash
git clone https://github.com/offline-agency/laravel-mongodb-blog.git
cd laravel-mongodb-blog
docker compose up --build
```

Open http://localhost:8000 and log in at http://localhost:8000/login with **test@test.com** / **demo**. Docker is the only requirement.

On every start, the container runs `php artisan blog:install`. It creates the indexes, and it seeds the demo data only when the database is empty, so a restart keeps your changes. `docker compose down -v` deletes the data.

| Task | Command |
|---|---|
| Use another port | `APP_PORT=8080 docker compose up --build` |
| Run the benchmark | `docker compose --profile benchmark run --rm app php artisan blog:benchmark --profile=smoke` |
| Run any Artisan command | `docker compose exec app php artisan mongo-sync:analyse` |

The CI job *Docker one-command install* builds the image and checks the pages on every push.

### Without Docker for PHP

```bash
git clone https://github.com/offline-agency/laravel-mongodb-blog.git
cd laravel-mongodb-blog

docker compose up -d mongo         # MongoDB 8.0 on 127.0.0.1:27017
composer install
npm install && npm run build

cp .env.example .env
php artisan key:generate
php artisan migrate                # MongoDB has no schema: this only creates the indexes
php artisan db:seed                # 10 categories, 50 articles, comments, one user, 3 desks, 7 authors
php artisan serve
```

Open http://127.0.0.1:8000. The admin is at http://127.0.0.1:8000/login: **test@test.com** / **demo**.

If Composer cannot reach GitHub anonymously (rate limit), give it a token: `composer config --global github-oauth.github.com <token>`.

## Walkthrough: one link, two documents

`Article` declares the link once. Everything else follows from this declaration.

```php
// app/Models/Article.php
protected $mongoRelation = [
    'categories' => [
        'type' => 'EmbedsMany',
        'model' => MiniCategory::class,   // what the article stores about a category
        'mode' => 'classic',
        'modelTarget' => Category::class,
        'methodOnTarget' => 'articles',   // where the category stores the article
        'modelOnTarget' => MiniArticle::class,
    ],
    'comments' => [
        'type' => 'HasMany',              // a referenced relation: comments are their own documents
        'model' => Comment::class,
        'has-target' => false,
        'foreignKey' => 'article_id',
        'onParentDelete' => 'delete',
    ],
];
```

All writes go through `App\Services\ArticleWriter` and `App\Services\CategoryWriter`. The admin forms (Livewire), the seeders, the tests and the benchmark all use them. The writer derives the number and the slug, and builds the category payload from the stored categories. Nothing the browser sends is copied into the documents as is.

```php
// app/Services/ArticleWriter.php
$number = ArticleNumber::next();   // atomic counter: getAID() was removed in 4.0

(new Article)->storeWithSync(new Request, [
    ...$this->plainFields($input, $number),            // title, excerpt, content, author, slug, ...
    'autoincrement_id' => $number,
    'categories' => $this->categoriesPayload($input['category_ids']),   // resolved on the server
    'comments' => json_encode([]),                     // 4.0 requires every relation in a full request
]);
```

**1. Create "Hello Mongo" in Travel.** One call writes the article and pushes a copy into the category:

```js
// articles
{ _id: ObjectId("…a1"), title: { en: "Hello Mongo" }, slug: { en: "hello-mongo-1" }, autoincrement_id: 1,
  categories: [ { ref_id: "…c1", name: { en: "Travel" }, slug: { en: "travel" }, img_path: "dog.jpeg", … } ] }

// categories
{ _id: ObjectId("…c1"), name: { en: "Travel" }, slug: { en: "travel" }, media_path: "dog.jpeg",
  articles: [ { ref_id: "…a1", title: { en: "Hello Mongo" }, slug: { en: "hello-mongo-1" }, autoincrement_id: 1, … } ] }
```

The category stores its image in `media_path`. Its copy in the article exposes it as `img_path`. That mapping lives in one place, `Category::getImgPathAttribute()`.

**2. Rename from the article list.** This is a partial request: only the title and the slug are sent, and the categories are left alone. The copy in Travel is updated too.

```php
$article->updateWithSync(new Request, ['title' => 'Hello MongoDB', 'slug' => 'hello-mongodb-1'], ['request_type' => 'partial']);
```

```diff
 // categories: Travel
- articles: [ { ref_id: "…a1", title: { en: "Hello Mongo" },   slug: { en: "hello-mongo-1" }, … } ]
+ articles: [ { ref_id: "…a1", title: { en: "Hello MongoDB" }, slug: { en: "hello-mongodb-1" }, … } ]
```

**3. Move it from Travel to Food in the edit form.** This is a full update. The copy is pulled from Travel and pushed into Food, and the article's own `categories` now points at Food.

```diff
 // articles
- categories: [ { ref_id: "…c1", name: { en: "Travel" }, … } ]
+ categories: [ { ref_id: "…c2", name: { en: "Food" }, … } ]
 // categories: Travel
- articles: [ { ref_id: "…a1", … } ]
+ articles: [ ]
 // categories: Food
- articles: [ ]
+ articles: [ { ref_id: "…a1", title: { en: "Hello MongoDB" }, … } ]
```

**4. Delete it.** `destroyWithSync()` removes the article, its copy in Food and its comments (`onParentDelete => delete`).

Deleting a *category* works the same way in the other direction. Delete Travel from an article linked to Travel and Food, and the article keeps Food. `tests/Feature/CategoryCrudTest.php` checks this over HTTP.

Open any article in the admin (**Articles → Edit**) to see the **Stored projections** panel. It reads both sides straight from MongoDB and marks each copy as *linked*, *stale copy* or *missing copy*. `tests/Feature/SyncLifecycleTest.php` replays the whole sequence above and checks the `ref_id` on both sides after a fresh read.

The category page (`/category/{slug}`) queries the articles collection on `categories.slug.en`, sorted by publication date and then by number. It is served by the `category_page` index that `php artisan migrate` creates.

## Every relationship type

laravel-mongo-auto-sync supports four relationship types: `EmbedsOne`, `EmbedsMany`, `HasOne` and `HasMany`. An embedded relationship can have a target collection that keeps a copy back (`EmbedsMany` or `EmbedsOne` on the target), or no target at all. Articles and categories use two of these combinations. The **Newsroom** (desks and authors: `/newsroom`, `/authors`, `/authors/{slug}` and **Admin → Authors / Desks**) uses the rest:

| Relationship | Target | Declared in | Example |
|---|---|---|---|
| `EmbedsMany` | `EmbedsMany` | `Article.categories` ↔ `Category.articles` | many-to-many: an article in several categories |
| `EmbedsOne` | `EmbedsMany` | `Author.desk` → `Desk.authors` | many-to-one: an author belongs to one desk, the desk embeds all its authors |
| `EmbedsMany` | `EmbedsOne` | `Desk.authors` → `Author.desk` | the inverse: renaming a desk updates the copy in every author |
| `EmbedsOne` | `EmbedsOne` | `Desk.head` ↔ `Author.headed_desk` | one-to-one: a desk has one head, an author heads at most one desk |
| `EmbedsOne` | none | `Author.website` | a value object stored inside the document |
| `EmbedsMany` | none | `Author.links` | a list of value objects stored inside the document |
| `HasOne` | none (referenced) | `Author.profile` → `author_profiles` | a separate document, updated in place by its `id` |
| `HasMany` | none (referenced) | `Article.comments` → `comments` | reader comments, deleted with the article (`onParentDelete: delete`) |

The public author page shows all of them with two queries: the author document (desk, headed desk, website and links are embedded) and its profile. `/newsroom` and `/authors` need one query each.

All writes go through `AuthorWriter` and `DeskWriter`. The edit pages have a **Stored documents** panel that reads both sides from MongoDB. `tests/Feature/NewsroomSyncTest.php` checks every relationship on both sides after a fresh read, and it ends with `mongo-sync:analyse` finding no anomaly.

**What the application does itself.** The synchronous sync writes and refreshes an `EmbedsOne` target, but it does not clear one. It removes only `EmbedsMany` copies (`RelationshipMongoTrait::batchHandleSubTarget`). The queued `SyncTargetJob` does clear them. So, on the synchronous path, these cases leave an old copy behind:
- changing or removing a desk head;
- deleting a desk;
- deleting an author who heads a desk.

Keeping `Desk.head` one-to-one is also up to the application. `App\Support\EmbedsOneTargets` clears those copies with one atomic update each, matched on `ref_id`. Without it, 6 of the 15 tests in `NewsroomSyncTest` fail, and `analyse` reports the stale copies.

**Payload format.** An `EmbedsOne` or `HasOne` payload is a JSON list holding one document (`[{...}]`), or `null` for none. A bare object is rejected with `InvalidRequestException`.

## AutoSync 4.0 features in the demo

| Feature | Where to see it |
|---|---|
| Full requests must name every relation (#55): `InvalidRequestException` before any write | `ArticleWriter` always sends `categories` and `comments`; `AutoSyncFeaturesTest` |
| Partial requests (`request_type => partial`) still update the target copies | Rename button in **Articles**; `ArticleWriter::rename()` |
| Atomic target writes (`$pull` / `$push` / `$set` on the targets) | every write; see the command counts in the benchmark |
| `sync_targets => false`, then repair | "Save without syncing the categories" in the article form, then **Sync health → Analyse / Repair** (`mongo-sync:analyse [--fix]`) |
| Background sync (`SyncTargetJob`, ids only, idempotent) | set `MONGO_AUTO_SYNC_BACKGROUND_SYNC=true` and run `php artisan queue:work mongodb`. **Sync health** shows the jobs waiting, running and failed in the MongoDB `jobs` collection, refreshes every 2 seconds while there are jobs, and can run the worker until the queue is empty. Note: `mongo-sync:sync-collection` and `analyse --fix` always queue their jobs on the sync queue, even when target sync is synchronous. |
| `HasMany` referenced relation with `onParentDelete` | reader comments on the article page (Livewire), deleted with the article |
| Unsafe `ref_id` values rejected | `AutoSyncFeaturesTest::test_an_unsafe_ref_id_is_rejected_before_writing` |
| `destroyWithSync(false)` keeps the target copies | `AutoSyncFeaturesTest` |
| Model checks and maintenance: `mongo-sync:check-config`, `mongo-sync:sync-collection` | **Sync health** buttons; `check-config` also runs in CI |
| Collection name from `$table` (the 3.x `$collection` property is gone) | `App\Models\*` |

Not shown: multi-document transactions (they need a replica set; the demo runs on a standalone server) and the tenancy context resolver.

## Benchmark

```bash
docker compose up -d mongo mysql
php artisan blog:benchmark --profile=smoke              # a few seconds; runs in CI
php artisan blog:benchmark --profile=full --seed=42 --output=storage/benchmarks/full.json
```

The command runs fourteen operations (six reads, eight writes) on five implementations of the same blog, with the same generated data:

| Implementation | Writes | Reads |
|---|---|---|
| MySQL | normalised tables, `article_category` pivot | joins |
| MongoDB refs | articles hold `category_ids`, no copies (no package) | a second query resolves the references |
| AutoSync sync | `ArticleWriter` with laravel-mongo-auto-sync, copies written inside the call | Eloquent, as in `HomeController` |
| AutoSync queue | the same, copies written by a queued `SyncTargetJob` | the same |
| Manual copies | the same documents kept in step by hand-written driver calls | the same |

Every sample is checked outside the timed interval: all implementations must return the same results, each changed article must be in the expected state with both directions of the link, and every link must be consistent after seeding and after the run. Any difference fails the run. The benchmark only uses databases named `blog_bench…`, and it refuses the demo and test databases before connecting.

**Published results** ([docs/benchmarks/v4.6.0](docs/benchmarks/v4.6.0/), laravel-mongo-auto-sync **v4.6.0**): GitHub Actions run [49933590657](https://github.com/offline-agency/laravel-mongodb-blog/actions/runs/49933590657), PHP 8.5.13, MongoDB 8.0.40 (standalone, default write concern), MySQL 8.4.13 (durable), one shared 4 vCPU runner per profile, links checked strictly. p50 in milliseconds (database commands per call) at 100,000 articles, 2,000 categories and 2 links per article:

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

What the numbers say:

- **Reads.** The embedded copies answer every page in one or two queries, with no join and no second lookup: about half the time of MySQL and of MongoDB with references on the article page. Category pages are where the gap grows with the data: at 100,000 articles the category detail takes 21.86 ms on MySQL and 2.08 ms embedded. At 10,000 articles the same MySQL query takes 1.22 ms and is faster than the embedded document (2.35 ms), which carries every article copy: see [medium](docs/benchmarks/v4.6.0/medium.md).
- **AutoSync writes.** The package reloads and updates every linked document and, since 4.2.0, reads the source revision and stamps each copy so that an older state never overwrites a newer one: 6–12 commands for a single-article write, 30–40 for a bulk operation on 5 articles, 90 for an import of 10. Single-article writes take 12–24 ms synchronously; with the queue the call returns in 2–9 ms and the copies are consistent 19–32 ms after the call started (`queued.consistency` in the report).
- **Hand-written copies** keep the same documents in step with 2–4 commands whatever the number of links, without that protection: 1–6 ms here, 11 ms for the import. The gap to AutoSync is the price of the package's generality and of its ordering guarantees, not of the embedded model.
- **Caveats.** Shared virtual machines, one repetition at this scale, MongoDB standalone with the default write concern against a durable MySQL (the `smoke-journaled` report is the journaled control). Compare implementations within one report; the command counts and query plans are the numbers that do not depend on the machine.

[docs/benchmarks/README.md](docs/benchmarks/README.md) explains the method, all profiles and how to read the files. The results of 4.1.0 ([docs/benchmarks/v4.1.0](docs/benchmarks/v4.1.0/)) and the earlier full run of 2026-11-29 ([blog-benchmark-full.md](docs/benchmarks/blog-benchmark-full.md)) are kept as records.

## Testing

```bash
docker compose up -d mongo mysql
composer test                      # PHPUnit against a real MongoDB (MySQL for the benchmark test)
node --test .github/release/release.test.mjs       # release automation, against a mocked GitHub API
```

**Coverage: 100% of the lines under `app/`**, measured with pcov in CI. Every *Tests (PHP …)* job (8.4, 8.5, 8.6) fails below 100%, and they are required checks on `main`, so the coverage badge cannot go stale. Locally, with pcov or Xdebug installed: `vendor/bin/phpunit --coverage-text`.

A few rules hold that number honestly:
- Nothing is excluded from the measurement.
- Code that nothing runs is deleted, not ignored.
- Machine-dependent code (git state, macOS or Linux hardware) takes its readers as parameters, so every branch is tested on any machine.
- The benchmark's integrity check is tested on deliberately corrupted data.

The tests use the `blog_testing` database and reset it before every test. `tests/Support/TestDatabaseGuard.php` refuses to drop any other database, and refuses outside the `testing` environment. A `MONGO_DATABASE` exported in your shell therefore makes the tests stop instead of wiping it.

Each test asserts the state stored in MongoDB after a fresh read:

| File | What it covers |
|---|---|
| `SyncLifecycleTest` | create, rename, move and delete, checked on both sides of the link |
| `EdgeCasesTest` | error paths: a write rejected by AutoSync in every admin form, the comment rate limit, the index migrations |
| `InstallCommandTest`, `DocsPageTest` | `blog:install` (what the Docker container runs) and the admin docs page |
| `NewsroomSyncTest`, `NewsroomAdminTest`, `AuthorPagesTest` | the other relationship types (desks and authors), their admin screens, `/newsroom` and the author pages |
| `ArticleCrudTest`, `CategoryCrudTest` | HTTP CRUD: validation, forged fields, 404s |
| `LivewireAdminTest` | the walkthrough, driven through the admin components |
| `AutoSyncFeaturesTest` | the 4.0 features listed above |
| `ApiUserTest` | `GET /api/user` behind `auth:api`: guests get a JSON 401, tokens see only `id`, `name`, `surname`, `email` |
| `tests/*/Benchmark` | statistics, target validation, fixtures, and runner failure on any mismatch; the smoke profile end to end; the integrity check on corrupted data; also checks that bulk-seeded documents match what `storeWithSync()` writes |

API tokens are stored hashed (`'hash' => true` in `config/auth.php`). Send the plain token as `Authorization: Bearer <token>`.

## How do I...?

**...show a multilingual field in a Blade view?** Fields flagged `is-ml` are stored as one value per language. `@ml` prints the value for the current locale:

```blade
<h2>@ml($article['title'])</h2>
<a href="{{ route('article-detail', [getTranslatedContent($article['slug'])]) }}">Read</a>
```

**...find a document by a translated slug?** Use dot notation with the current locale:

```php
Article::where('slug.'.cl(), $slug)->first();   // slug.en on an English site
```

**...change one field without sending the whole form?** Send a partial request. The copies in the categories are still updated ([`ArticleWriter::rename()`](app/Services/ArticleWriter.php)):

```php
$article->updateWithSync(new Request, ['title' => 'Hello MongoDB', 'slug' => 'hello-mongodb-1'], ['request_type' => 'partial']);
```

**...remove every document of a model, and its copies?** This deletes data: it runs `destroyWithSync()` on every row.

```bash
php artisan drop:collection category    # the name of a model in app/Models
```

## Troubleshooting

- **`Class "MongoDB\Driver\Manager" not found`**: the `mongodb` extension is not loaded for the PHP binary you are using. Check with `php -m | grep mongodb`.
- **Connection refused or timeouts**: start MongoDB (`docker compose up -d mongo`), check `MONGO_HOST` and `MONGO_PORT` in `.env`, then run `php artisan config:clear`.
- **`InvalidRequestException` when saving a model**: in AutoSync 4.0 a full request must name every relation of the model. Send every relation, as `ArticleWriter::create()` and `update()` do, or send only the fields you change with `['request_type' => 'partial']`.
- **A category shows a stale or missing copy of an article**: open **Sync health** in the admin and run **Analyse references**, then **Repair missing back references** (`php artisan mongo-sync:analyse --fix`).

## Documentation

- [How it works](docs/how-it-works.md): the models, the `$items` flags, `$mongoRelation`, the sync calls and their options
- [Benchmark method](docs/benchmarks/README.md)
- [`llms.txt`](llms.txt): a summary of the project for AI assistants

## Releases

Every pull request merged into `main` becomes a release once CI has passed on its merge commit (`.github/workflows/release.yml`):

- The first release is **v1.0.0**, for the activation pull request named in `.github/release/release-config.json` (#7).
- After that, the label picks the bump: `release:major`, `release:minor` or `release:patch`. No label means a patch. Two release labels on one pull request fail the `Release label` check and the release.
- The required checks are the `Tests (PHP 8.4)`, `Tests (PHP 8.5)`, `Tests (PHP 8.6)` and `Benchmark smoke` jobs. The merge commit must be reachable from `main`.
- The tag is an annotated `vX.Y.Z` on the merge commit. Both the tag and the GitHub release carry a `release-metadata` line, so re-runs change nothing.
- A run releases every pending pull request in merge order: one that was missed is released before the one that triggered the run. A tag without its release gets the release. A release tag pointing at another commit stops the run.
- Runs are serialized. A manual run (**Actions → Release → Run workflow**) is a dry run unless `dry_run` is unchecked, and a dry run sends no write requests.

The workflow listens to `main`. In **Settings → Branches**, mark `Tests (PHP 8.4)`, `Tests (PHP 8.5)`, `Tests (PHP 8.6)`, `Benchmark smoke` and `Release label` as required checks for `main`, so a pull request with a red job cannot be merged and block the releases queued behind it. The three `release:*` labels must exist in the repository.

## Screenshots

#### Home: last articles

![Home: last articles](public/images/screenshots/home_last_articles.jpg)

#### Category list

![Category list](public/images/screenshots/categories_list.jpg)

#### Category detail

![Category detail](public/images/screenshots/category_detail.jpg)

#### Article detail

![Article detail](public/images/screenshots/article_detail.jpg)

#### Login (test@test.com / demo)

![Login](public/images/screenshots/login.jpg)

#### Dashboard

![Dashboard](public/images/screenshots/dashboard.png)

#### Articles, with quick rename

![Articles](public/images/screenshots/admin_articles.png)

#### Edit article

![Edit article](public/images/screenshots/admin_article_edit.png)

#### Stored projections

![Stored projections](public/images/screenshots/admin_projection_inspector.png)

#### Sync health

![Sync health](public/images/screenshots/admin_sync_health.png)

## Contributing

Please see [Contributing](CONTRIBUTING.md) for details.

## Security

If you discover a security issue, please follow [SECURITY.md](SECURITY.md) instead of using the issue tracker.

## Credits

- [Giacomo Fabbian](https://github.com/Giacomo92)
- [All Contributors](../../contributors)

## About us

Offline Agency is a web design agency based in Padua, Italy. You'll find an overview of our projects [on our website](https://offlineagency.it).

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
