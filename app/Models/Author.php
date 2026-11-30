<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * A newsroom author. Between them, Author and Desk use every relationship type of laravel-mongo-auto-sync:
 *
 * - desk         EmbedsOne with an EmbedsMany target   (many authors -> one desk, copied into Desk.authors)
 * - headed_desk  EmbedsOne with an EmbedsOne target    (one-to-one with Desk.head)
 * - website      EmbedsOne without target              (a value object stored inside the author)
 * - links        EmbedsMany without target             (a list of value objects)
 * - profile      HasOne, referenced                    (a separate author_profiles document)
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property mixed $desk
 * @property mixed $headed_desk
 * @property mixed $website
 * @property mixed $links
 * @property AuthorProfile|null $profile
 */
class Author extends MDModel
{
    protected $table = 'authors';

    protected $items = [
        'name' => [],
        'slug' => [],
    ];

    protected $mongoRelation = [
        'desk' => [
            'type' => 'EmbedsOne',
            'mode' => 'classic',
            'model' => MiniDesk::class,
            'modelTarget' => Desk::class,
            'methodOnTarget' => 'authors',
            'modelOnTarget' => MiniAuthor::class,
            'typeOnTarget' => 'EmbedsMany',
        ],
        'headed_desk' => [
            'type' => 'EmbedsOne',
            'mode' => 'classic',
            'model' => MiniDesk::class,
            'modelTarget' => Desk::class,
            'methodOnTarget' => 'head',
            'modelOnTarget' => MiniAuthor::class,
            'typeOnTarget' => 'EmbedsOne',
        ],
        'website' => [
            'type' => 'EmbedsOne',
            'model' => MiniLink::class,
            'has-target' => false,
        ],
        'links' => [
            'type' => 'EmbedsMany',
            'model' => MiniLink::class,
            'has-target' => false,
        ],
        'profile' => [
            'type' => 'HasOne',
            'model' => AuthorProfile::class,
            'has-target' => false,
            'foreignKey' => 'author_id',
            'onParentDelete' => 'delete',
        ],
    ];

    public function desk()
    {
        return $this->embedsOne(MiniDesk::class);
    }

    public function headed_desk()
    {
        return $this->embedsOne(MiniDesk::class);
    }

    public function website()
    {
        return $this->embedsOne(MiniLink::class);
    }

    public function links()
    {
        return $this->embedsMany(MiniLink::class);
    }

    public function profile()
    {
        return $this->hasOne(AuthorProfile::class, 'author_id');
    }
}
