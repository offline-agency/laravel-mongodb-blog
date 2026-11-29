<?php

namespace App\Services;

use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Category writes through laravel-mongo-auto-sync.
 */
final class CategoryWriter
{
    /**
     * @param  array{name: string, description: string, media_path: string}  $input
     */
    public function create(array $input): Category
    {
        return (new Category)->storeWithSync(new Request, [
            ...$this->fields($input),
            'articles' => json_encode([]),
        ]);
    }

    /**
     * A partial request: the embedded article list is not sent, so it stays as it is, and every
     * linked article receives the new name, slug, description and image in its MiniCategory.
     *
     * @param  array{name: string, description: string, media_path: string}  $input
     */
    public function update(Category $category, array $input): Category
    {
        return self::fresh($category)->updateWithSync(new Request, $this->fields($input), ['request_type' => 'partial']);
    }

    /**
     * Deletes the category and removes its MiniCategory from every linked article.
     */
    public function delete(Category $category): void
    {
        self::fresh($category)->destroyWithSync();
    }

    /**
     * AutoSync reads the linked articles from the instance in memory: always start from the stored document.
     */
    private static function fresh(Category $category): Category
    {
        return Category::findOrFail($category->getKey());
    }

    /**
     * @param  array{name: string, description: string, media_path: string}  $input
     * @return array<string, string>
     */
    private function fields(array $input): array
    {
        return [
            'name' => $input['name'],
            'slug' => Str::slug($input['name']),
            'description' => $input['description'],
            'media_path' => $input['media_path'],
        ];
    }
}
