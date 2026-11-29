<?php

namespace App\Benchmark\Adapters;

use App\Benchmark\Fixtures;

/**
 * One storage implementation of the blog. Only the six operation methods are timed.
 *
 * Logical results use fixture identifiers: the article number and the category slug.
 */
interface Adapter
{
    public function name(): string;

    /** Drop the dedicated database, create the schema and indexes, seed the fixtures. */
    public function setUp(Fixtures $fixtures): void;

    /** Database commands/statements issued since the last call. */
    public function takeCounts(): array;

    public function startCounting(): void;

    /** @return array<string, mixed>|null */
    public function readArticleDetail(string $slug): ?array;

    /** @return array{category: string|null, articles: list<array{id: int, title: string, categories: list<string>}>, has_more: bool} */
    public function readCategoryPage(string $slug): array;

    /** @param array<string, mixed> $article */
    public function createArticle(array $article): void;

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

    /** @param array{id: int} $delete */
    public function deleteArticle(array $delete): void;

    /**
     * The stored state of one article, both directions of the link.
     *
     * @return array{exists: bool, title: string|null, slug: string|null, categories: list<string>, copies: array<string, string>}
     */
    public function state(int $id): array;

    /** @return list<string> every inconsistency found in the whole data set */
    public function integrity(): array;

    /** @return array<string, mixed> server version, durability and layout facts */
    public function environment(): array;
}
