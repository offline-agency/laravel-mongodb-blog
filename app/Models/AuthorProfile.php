<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * The profile of an author, stored in its own collection and referenced by author_id.
 * Written through Author::storeWithSync() / updateWithSync() as a HasOne relationship.
 *
 * @property string $id
 * @property string $author_id
 * @property string $bio
 */
class AuthorProfile extends MDModel
{
    protected $table = 'author_profiles';

    protected $items = [
        'bio' => [],
    ];
}
