<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

/**
 * A link stored inside an author (Author::website and Author::links). It has no target
 * collection: nothing else holds a copy, so nothing has to be kept in sync.
 *
 * @property string|null $label
 * @property string|null $url
 */
class MiniLink extends DefaultMini
{
    protected $items = [
        'label' => [],
        'url' => [],
    ];
}
