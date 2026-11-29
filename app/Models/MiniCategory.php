<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

/**
 * The copy of a Category embedded in Article::categories.
 *
 * @property string $ref_id
 * @property array<string, string> $name
 * @property array<string, string> $slug
 * @property array<string, string> $description
 * @property string|null $img_path
 */
class MiniCategory extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'name' => [
            'is-ml' => true,
        ],
        'slug' => [
            'is-ml' => true,
        ],
        'description' => [
            'is-ml' => true,
        ],
        'img_path' => [],
    ];

    /**
     * The relationship payload for one category, built from the stored category.
     *
     * Every MiniCategory item is read from the source attribute of the same name, so img_path
     * goes through Category::getImgPathAttribute() exactly as it does during target sync.
     *
     * @return array<string, mixed>
     */
    public static function payloadFor(Category $category): array
    {
        $payload = [];

        foreach ((new self)->getItems() as $key => $item) {
            $payload[$key] = $key === 'ref_id'
                ? (string) $category->getKey()
                : (isML($item) ? getTranslatedContent($category->{$key}) : $category->{$key});
        }

        return $payload;
    }
}
