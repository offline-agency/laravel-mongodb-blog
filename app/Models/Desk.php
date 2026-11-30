<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * A newsroom desk (Travel, Food, ...). The other side of the two Author relationships:
 *
 * - authors  EmbedsMany with an EmbedsOne target  (inverse of Author.desk)
 * - head     EmbedsOne with an EmbedsOne target   (inverse of Author.headed_desk, one-to-one)
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property string $description
 * @property mixed $authors
 * @property mixed $head
 */
class Desk extends MDModel
{
    protected $table = 'desks';

    protected $items = [
        'name' => [],
        'slug' => [],
        'description' => [],
    ];

    protected $mongoRelation = [
        'authors' => [
            'type' => 'EmbedsMany',
            'mode' => 'classic',
            'model' => MiniAuthor::class,
            'modelTarget' => Author::class,
            'methodOnTarget' => 'desk',
            'modelOnTarget' => MiniDesk::class,
            'typeOnTarget' => 'EmbedsOne',
        ],
        'head' => [
            'type' => 'EmbedsOne',
            'mode' => 'classic',
            'model' => MiniAuthor::class,
            'modelTarget' => Author::class,
            'methodOnTarget' => 'headed_desk',
            'modelOnTarget' => MiniDesk::class,
            'typeOnTarget' => 'EmbedsOne',
        ],
    ];

    public function authors()
    {
        return $this->embedsMany(MiniAuthor::class);
    }

    public function head()
    {
        return $this->embedsOne(MiniAuthor::class);
    }
}
