<?php

namespace Tests\Concerns;

use App\Models\Article;
use App\Models\Category;
use App\Services\ArticleWriter;
use App\Services\CategoryWriter;
use App\User;
use Database\Seeders\UsersTableSeeder;
use Illuminate\Support\Facades\DB;

trait SeedsBlog
{
    /**
     * The demo user of the seeder (test@test.com / demo).
     */
    protected function seedUser(): User
    {
        $this->seed(UsersTableSeeder::class);

        return User::where('email', 'test@test.com')->firstOrFail();
    }

    /**
     * Create a category the same way the admin does.
     */
    protected function seedCategory(string $name = 'Travel', string $image = 'dog.jpeg'): Category
    {
        return app(CategoryWriter::class)->create([
            'name' => $name,
            'description' => 'About '.$name,
            'media_path' => $image,
        ]);
    }

    /**
     * Create an article linked to the given categories the same way the admin does.
     *
     * @param  Category|list<Category>  $categories
     */
    protected function seedArticle(Category|array $categories, string $title = 'Hello Mongo'): Article
    {
        return app(ArticleWriter::class)->create($this->articleInput($categories, $title));
    }

    /**
     * @param  Category|list<Category>  $categories
     * @return array{title: string, excerpt: string, content: string, author: string, media_path: string, publication_date: string, category_ids: list<string>}
     */
    protected function articleInput(Category|array $categories, string $title = 'Hello Mongo'): array
    {
        $categories = $categories instanceof Category ? [$categories] : $categories;

        return [
            'title' => $title,
            'excerpt' => 'Excerpt of '.$title,
            'content' => 'Content of '.$title,
            'author' => 'Jane Doe',
            'media_path' => 'dog.jpeg',
            'publication_date' => '2026-03-14 10:00:00',
            'category_ids' => array_map(fn (Category $category) => (string) $category->getKey(), $categories),
        ];
    }

    /**
     * The persisted document, read straight from MongoDB (no model cache, no accessors).
     *
     * @return array<string, mixed>|null
     */
    protected function rawDocument(string $collection, string $id): ?array
    {
        $document = DB::connection('mongodb')->getDatabase()->selectCollection($collection)->findOne(
            ['_id' => new \MongoDB\BSON\ObjectId($id)],
            ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
        );

        return $document;
    }

    /**
     * The ref_id values of an embedded list in a raw document, as strings.
     *
     * @param  array<string, mixed>|null  $document
     * @return list<string>
     */
    protected function refIds(?array $document, string $field): array
    {
        return array_map(fn (array $mini) => (string) $mini['ref_id'], $document[$field] ?? []);
    }

    /**
     * @param  array<string, mixed>|null  $document
     * @return array<string, mixed>|null
     */
    protected function embedded(?array $document, string $field, string $refId): ?array
    {
        foreach ($document[$field] ?? [] as $mini) {
            if ((string) $mini['ref_id'] === $refId) {
                return $mini;
            }
        }

        return null;
    }

    protected function articleSlug(Article $article): string
    {
        return getTranslatedContent($article->slug);
    }

    protected function categorySlug(Category $category): string
    {
        return getTranslatedContent($category->slug);
    }
}
