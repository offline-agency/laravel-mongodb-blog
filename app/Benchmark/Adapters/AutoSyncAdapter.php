<?php

namespace App\Benchmark\Adapters;

use App\Benchmark\Fixtures;
use App\Models\Article;
use App\Services\ArticleWriter;

/**
 * The blog itself: ArticleWriter and the Article / Category models with laravel-mongo-auto-sync
 * (storeWithSync, updateWithSync, destroyWithSync), on the "mongodb" connection pointed at the
 * benchmark database by the command.
 */
final class AutoSyncAdapter extends MongoAdapter
{
    public function __construct(string $databaseName, private readonly ArticleWriter $writer)
    {
        parent::__construct('mongodb', $databaseName);
    }

    public function name(): string
    {
        return 'mongodb_autosync';
    }

    public function createArticle(array $article): void
    {
        // what the admin form posts: the selected category ids
        $created = $this->writer->create([
            'title' => $article['title'],
            'excerpt' => $article['excerpt'],
            'content' => $article['content'],
            'author' => $article['author'],
            'media_path' => $article['media_path'],
            'publication_date' => $article['publication_date'],
            'category_ids' => array_map(fn (string $slug) => $this->categoryIds[$slug], $article['categories']),
        ]);

        $this->articleIds[(int) $created->autoincrement_id] = (string) $created->id;
    }

    public function renameArticle(array $rename): void
    {
        // the quick rename of the admin list: a partial updateWithSync()
        $this->writer->rename(Article::findOrFail($this->articleIds[$rename['id']]), $rename['title']);
    }

    public function prepareReassign(array $move, array $current): mixed
    {
        // the edit form, already filled with the stored values, with one category swapped
        return [
            'title' => $current['title'],
            'excerpt' => $current['excerpt'],
            'content' => $current['content'],
            'author' => $current['author'],
            'media_path' => $current['media_path'],
            'publication_date' => $current['publication_date'],
            'category_ids' => array_map(
                fn (string $slug) => $this->categoryIds[$slug === $move['from'] ? $move['to'] : $slug],
                $current['categories'],
            ),
        ];
    }

    public function reassignArticle(array $move, mixed $prepared): void
    {
        $this->writer->update(Article::findOrFail($this->articleIds[$move['id']]), $prepared);
    }

    public function deleteArticle(array $delete): void
    {
        $this->writer->delete(Article::findOrFail($this->articleIds[$delete['id']]));
    }

    public function setUp(Fixtures $fixtures): void
    {
        parent::setUp($fixtures);
    }
}
