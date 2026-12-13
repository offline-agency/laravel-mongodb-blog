<?php

namespace App\Benchmark\Adapters;

use App\Benchmark\Fixtures;

/**
 * One storage implementation of the blog. Only the operation methods are timed.
 *
 * Logical results use fixture identifiers: the article number and the category slug.
 */
interface Adapter
{
    public function name(): string;

    /** One line for the report: what this implementation is. */
    public function description(): string;

    /** Drop the dedicated database, create the schema and indexes, seed the fixtures. */
    public function setUp(Fixtures $fixtures): void;

    /** Called before every timed call, outside the timed interval (switches shared connections). */
    public function activate(): void;

    /** Database commands/statements issued since startCounting(). */
    public function takeCounts(): array;

    public function startCounting(): void;

    // ---- timed operations --------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function readArticleDetail(string $slug): ?array;

    /** @return array<string, mixed>|null the same shape as readArticleDetail() */
    public function readArticleById(int $id): ?array;

    /** @return array{category: string|null, articles: list<array{id: int, title: string, categories: list<string>}>, has_more: bool} */
    public function readCategoryPage(string $slug): array;

    /**
     * Articles published in [from, to], newest first, page `page` of Fixtures::PAGE_SIZE.
     *
     * @param  array{from: string, to: string, page: int}  $query
     * @return array{articles: list<array{id: int, title: string, publication_date: string, categories: list<string>}>, has_more: bool}
     */
    public function readFilteredPage(array $query): array;

    /**
     * The home page: every article, newest first, page `page` of Fixtures::PAGE_SIZE.
     *
     * @return array{articles: list<array{id: int, title: string, publication_date: string, categories: list<string>}>, has_more: bool}
     */
    public function readArticleList(int $page): array;

    /**
     * A category read from its own side, as the screens that start from the category show it: its name,
     * its description and every article that links to it, newest first.
     *
     * @return array{category: array{name: string, description: string}|null, articles: list<array{id: int, title: string, publication_date: string}>}
     */
    public function readCategoryDetail(string $slug): array;

    /** @param array<string, mixed> $article */
    public function createArticle(array $article): void;

    /** @param list<array<string, mixed>> $articles  each with its own slug */
    public function importArticles(array $articles): void;

    /** @param array{id: int, title: string, slug: string} $rename */
    public function renameArticle(array $rename): void;

    /**
     * Work done by the user interface before the request, outside the timed interval.
     *
     * @param  array{id: int, from: string, to: string}  $move
     * @param  array<string, mixed>  $current  the article as the form shows it
     */
    public function prepareReassign(array $move, array $current): mixed;

    /** @param array{id: int, from: string, to: string} $move */
    public function reassignArticle(array $move, mixed $prepared): void;

    /** @param array{ids: list<int>, publication_date: string} $update */
    public function bulkUpdateArticles(array $update): void;

    /** @param array{slug: string, name: string, description: string} $rename */
    public function renameCategory(array $rename): void;

    /** @param array{id: int} $delete */
    public function deleteArticle(array $delete): void;

    /** @param array{ids: list<int>} $delete */
    public function bulkDeleteArticles(array $delete): void;

    // ---- asynchronous completion (never part of the response time) ---------------------------

    /**
     * Wait until the work the last timed call left behind is done.
     *
     * @param  float  $startedAt  microtime(true) taken just before the timed call
     * @return array{consistent_ms: float, jobs: int, job_ms: float}|null null when the call does all its work itself
     */
    public function settle(float $startedAt): ?array;

    // ---- verification (never timed) ----------------------------------------------------------

    /**
     * The stored state of one article, both directions of the link.
     *
     * @return array{exists: bool, title: string|null, slug: string|null, publication_date: string|null, categories: list<string>, copies: array<string, string>}
     */
    public function state(int $id): array;

    /**
     * @return array{name: string|null, stale_copies: int} stale_copies: articles whose copy of the category differs from it
     */
    public function categoryState(string $slug): array;

    /** @return list<string> every inconsistency found in the whole data set */
    public function integrity(): array;

    /**
     * How the database runs one read: index used and documents/rows examined.
     *
     * @return array{indexes: list<string>, full_scan: bool, examined: int|null, returned: int|null}
     */
    public function explain(string $operation, mixed $input): array;

    /** @return array{data_bytes: int, index_bytes: int} size of the data set and its indexes */
    public function storage(): array;

    /** @return array<string, mixed> server version, durability and layout facts */
    public function environment(): array;
}
