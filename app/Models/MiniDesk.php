<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

/**
 * The copy of a Desk embedded in Author::desk and Author::headed_desk.
 *
 * @property string|null $ref_id
 * @property string|null $name
 * @property string|null $slug
 */
class MiniDesk extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'name' => [],
        'slug' => [],
    ];

    /**
     * @return array{ref_id: string, name: string, slug: string}
     */
    public static function payloadFor(Desk $desk): array
    {
        return ['ref_id' => (string) $desk->getKey(), 'name' => (string) $desk->name, 'slug' => (string) $desk->slug];
    }
}
