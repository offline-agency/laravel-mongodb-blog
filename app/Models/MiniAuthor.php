<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

/**
 * The copy of an Author embedded in Desk::authors and Desk::head.
 *
 * @property string $ref_id
 * @property string $name
 * @property string $slug
 */
class MiniAuthor extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'name' => [],
        'slug' => [],
    ];

    /**
     * @return array{ref_id: string, name: string, slug: string}
     */
    public static function payloadFor(Author $author): array
    {
        return ['ref_id' => (string) $author->getKey(), 'name' => (string) $author->name, 'slug' => (string) $author->slug];
    }
}
