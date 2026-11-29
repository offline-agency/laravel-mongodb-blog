<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * A reader comment, stored in its own collection and referenced by article_id.
 *
 * It is written through Article::updateWithSync() as a HasMany referenced relationship,
 * a feature of laravel-mongo-auto-sync 4.0.
 *
 * @property string $id
 * @property string $article_id
 * @property string $author
 * @property string $body
 */
class Comment extends MDModel
{
    protected $table = 'comments';

    protected $items = [
        'author' => [],
        'body' => [],
    ];
}
