<?php

namespace App\Services;

use App\Models\Article;
use App\Models\Category;
use App\Models\Comment;
use App\Models\MiniCategory;
use App\Support\ArticleNumber;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Every article write of the blog goes through laravel-mongo-auto-sync.
 *
 * Input is validated by the caller (form request or Livewire rules). This class derives the
 * fields the user never types (number, slug), resolves the selected categories on the server
 * and builds the relationship payloads from the stored categories, never from the browser.
 */
class ArticleWriter
{
    /**
     * @param  array{title: string, excerpt: string, content: string, author: string, media_path: string, publication_date: string, category_ids: list<string>, slug?: string}  $input
     */
    public function create(array $input, bool $syncTargets = true): Article
    {
        $number = ArticleNumber::next();

        return (new Article)->storeWithSync(new Request, [
            ...$this->plainFields($input, $number),
            'autoincrement_id' => $number,
            'categories' => $this->categoriesPayload($input['category_ids']),
            'comments' => json_encode([]),
        ], ['sync_targets' => $syncTargets]);
    }

    /**
     * A full update: every item and every relationship key is sent (#55). The number assigned at
     * creation is kept, and the current comments are sent back so that they are retained.
     *
     * @param  array{title: string, excerpt: string, content: string, author: string, media_path: string, publication_date: string, category_ids: list<string>}  $input
     */
    public function update(Article $article, array $input, bool $syncTargets = true): Article
    {
        $article = self::fresh($article);
        $number = (int) $article->autoincrement_id;

        return $article->updateWithSync(new Request, [
            ...$this->plainFields($input, $number),
            'autoincrement_id' => $number,
            'categories' => $this->categoriesPayload($input['category_ids']),
            'comments' => $this->commentsPayload($article),
        ], ['sync_targets' => $syncTargets]);
    }

    /**
     * A partial request: only the title and the slug are sent. The categories and comments are left
     * as they are, and the categories still receive the new title in their MiniArticle copy.
     */
    public function rename(Article $article, string $title): Article
    {
        $article = self::fresh($article);

        return $article->updateWithSync(new Request, [
            'title' => $title,
            'slug' => self::slug($title, (int) $article->autoincrement_id),
        ], ['request_type' => 'partial']);
    }

    /**
     * Adds a reader comment through the HasMany referenced relationship (partial request).
     */
    public function addComment(Article $article, string $author, string $body): Article
    {
        $article = self::fresh($article);
        $comments = json_decode($this->commentsPayload($article), true);
        $comments[] = ['author' => $author, 'body' => $body];

        return $article->updateWithSync(new Request, [
            'comments' => json_encode($comments),
        ], ['request_type' => 'partial']);
    }

    /**
     * Removes the article from every category it is copied into and deletes its comments.
     */
    public function delete(Article $article): void
    {
        self::fresh($article)->destroyWithSync();
    }

    /**
     * AutoSync decides which targets to clean from the links held in memory, so an instance read
     * before another write (another request, a Livewire round trip) would leave obsolete copies.
     */
    private static function fresh(Article $article): Article
    {
        return Article::findOrFail($article->getKey());
    }

    public static function slug(string $title, int $number): string
    {
        return Str::slug($title).'-'.$number;
    }

    /**
     * @param  array{title: string, excerpt: string, content: string, author: string, media_path: string, publication_date: string, slug?: string}  $input
     * @return array<string, string>
     */
    private function plainFields(array $input, int $number): array
    {
        return [
            'title' => $input['title'],
            'excerpt' => $input['excerpt'],
            'content' => $input['content'],
            'author' => $input['author'],
            'media_path' => $input['media_path'],
            'publication_date' => CarbonImmutable::parse($input['publication_date'], 'UTC')->toDateTimeString(),
            // an import keeps the slug of its source; otherwise the slug is derived from the title and number
            'slug' => $input['slug'] ?? self::slug($input['title'], $number),
        ];
    }

    /**
     * @param  list<string>  $categoryIds
     */
    private function categoriesPayload(array $categoryIds): string
    {
        $categoryIds = array_values(array_unique(array_map('strval', $categoryIds)));
        $categories = Category::whereIn('id', $categoryIds)->get()->keyBy(fn (Category $category) => (string) $category->getKey());

        $missing = array_diff($categoryIds, $categories->keys()->all());
        if ($missing !== []) {
            throw ValidationException::withMessages(['category_ids' => 'One or more selected categories do not exist.']);
        }

        // keep the order chosen by the user
        return json_encode(array_map(
            fn (string $id) => MiniCategory::payloadFor($categories[$id]),
            $categoryIds,
        ));
    }

    private function commentsPayload(Article $article): string
    {
        return json_encode($article->comments()->get()->map(fn (Comment $comment) => [
            'id' => (string) $comment->getKey(),
            'author' => $comment->author,
            'body' => $comment->body,
        ])->values()->all());
    }
}
