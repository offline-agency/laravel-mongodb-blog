<?php

namespace App\Benchmark\Adapters;

use App\Models\Article;
use App\Models\Category;
use App\Services\ArticleWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The blog itself: ArticleWriter and the Article / Category models with laravel-mongo-auto-sync
 * (storeWithSync, updateWithSync, destroyWithSync) on the "mongodb" connection, with the target
 * collections written inside the call (use_background_sync = false).
 *
 * The package has no bulk API: an import, a bulk update and a bulk delete call the sync method
 * once per article, which is what an application using it does.
 */
class AutoSyncAdapter extends MongoAdapter
{
    /** The database the shared "mongodb" connection currently points at (one per process). */
    private static ?string $active = null;

    public function __construct(string $databaseName, private readonly ArticleWriter $writer, private readonly string $host = '', private readonly int $port = 0)
    {
        parent::__construct('mongodb', $databaseName);
    }

    protected function stampsSources(): bool
    {
        return true;
    }

    public function name(): string
    {
        return 'mongodb_autosync';
    }

    public function description(): string
    {
        return 'MongoDB, laravel-mongo-auto-sync: storeWithSync/updateWithSync/destroyWithSync write the target copies inside the call';
    }

    protected function backgroundSync(): bool
    {
        return false;
    }

    /**
     * Point the blog's "mongodb" connection, its queue and the package at this adapter's database.
     * Outside the timed interval; the reconnection is paid by the warm-up samples.
     */
    public function activate(): void
    {
        config(['laravel-mongo-auto-sync.use_background_sync' => $this->backgroundSync()]);
        if (self::$active === $this->databaseName && DB::connection('mongodb')->getDatabaseName() === $this->databaseName) {
            return;
        }
        $settings = ['database.connections.mongodb.database' => $this->databaseName, 'database.connections.mongodb.dsn' => null];
        if ($this->host !== '') {
            $settings += ['database.connections.mongodb.host' => $this->host, 'database.connections.mongodb.port' => $this->port];
        }
        config($settings);
        DB::purge('mongodb');
        DB::connection('mongodb')->getDatabase()->command(['ping' => 1]);
        self::$active = $this->databaseName;
    }

    public static function forgetActiveConnection(): void
    {
        self::$active = null;
    }

    public function createArticle(array $article): void
    {
        // what the admin form posts: the selected category ids
        $this->remember($this->writer->create($this->input($article)));
    }

    public function importArticles(array $articles): void
    {
        foreach ($articles as $article) {
            $this->remember($this->writer->create($this->input($article)));
        }
    }

    /**
     * @param  array<string, mixed>  $article
     * @return array{title: string, excerpt: string, content: string, author: string, media_path: string, publication_date: string, category_ids: list<string>, slug?: string}
     */
    private function input(array $article): array
    {
        return [
            'title' => $article['title'],
            'excerpt' => $article['excerpt'],
            'content' => $article['content'],
            'author' => $article['author'],
            'media_path' => $article['media_path'],
            'publication_date' => $article['publication_date'],
            'category_ids' => array_map(fn (string $slug) => $this->categoryIds[$slug], $article['categories']),
        ] + (isset($article['slug']) ? ['slug' => $article['slug']] : []);
    }

    private function remember(Article $created): void
    {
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

    public function bulkUpdateArticles(array $update): void
    {
        // a partial updateWithSync() per article: the MiniArticle copies carry the publication date
        foreach ($update['ids'] as $id) {
            Article::findOrFail($this->articleIds[$id])->updateWithSync(new Request, [
                'publication_date' => $update['publication_date'],
            ], ['request_type' => 'partial']);
        }
    }

    public function renameCategory(array $rename): void
    {
        // a partial updateWithSync() on the category: every linked article gets the new MiniCategory
        Category::findOrFail($this->categoryIds[$rename['slug']])->updateWithSync(new Request, [
            'name' => $rename['name'],
            'description' => $rename['description'],
        ], ['request_type' => 'partial']);
    }

    public function deleteArticle(array $delete): void
    {
        $this->writer->delete(Article::findOrFail($this->articleIds[$delete['id']]));
    }

    public function bulkDeleteArticles(array $delete): void
    {
        foreach ($delete['ids'] as $id) {
            $this->writer->delete(Article::findOrFail($this->articleIds[$id]));
        }
    }
}
