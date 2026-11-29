<?php

namespace App\Support;

use MongoDB\Database;

/**
 * The MongoDB indexes behind the blog's queries. Created by the migration for the demo
 * database and by the benchmark for its own databases, so both measure the same layout.
 */
final class BlogIndexes
{
    /**
     * @return array<string, list<array{key: array<string, int>, name: string, unique?: bool}>>
     */
    public static function definitions(): array
    {
        $locale = cl() ?: 'en';

        return [
            'articles' => [
                // article detail: /{slug}
                ['key' => ["slug.$locale" => 1], 'name' => 'slug_unique', 'unique' => true],
                // home page: newest first, stable order for equal dates
                ['key' => ['publication_date' => -1, 'autoincrement_id' => -1], 'name' => 'publication_order'],
                // category page: /category/{slug}, reads the MiniCategory copies
                ['key' => ["categories.slug.$locale" => 1, 'publication_date' => -1, 'autoincrement_id' => -1], 'name' => 'category_page'],
                ['key' => ['autoincrement_id' => 1], 'name' => 'number_unique', 'unique' => true],
            ],
            'categories' => [
                ['key' => ["slug.$locale" => 1], 'name' => 'slug_unique', 'unique' => true],
                // where is this article copied? (projection inspector, manual sync baseline)
                ['key' => ['articles.ref_id' => 1], 'name' => 'article_copies'],
            ],
            'comments' => [
                ['key' => ['article_id' => 1, 'created_at' => 1], 'name' => 'article_comments'],
            ],
        ];
    }

    public static function create(Database $database): void
    {
        foreach (self::definitions() as $collection => $indexes) {
            $database->selectCollection($collection)->createIndexes($indexes);
        }
    }

    public static function drop(Database $database): void
    {
        foreach (self::definitions() as $collection => $indexes) {
            foreach ($indexes as $index) {
                try {
                    $database->selectCollection($collection)->dropIndex($index['name']);
                } catch (\MongoDB\Driver\Exception\CommandException) {
                    // already absent
                }
            }
        }
    }
}
