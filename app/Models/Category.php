<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * A category document. It embeds a MiniArticle copy of every article that links to it.
 *
 * @property string $id
 * @property array<string, string> $name
 * @property array<string, string> $slug
 * @property array<string, string> $description
 * @property string|null $media_path
 * @property-read string|null $img_path The image as it is called in the MiniCategory projection.
 * @property mixed $articles
 */
class Category extends MDModel
{
    protected $table = 'categories';

    protected $items = [
        'name' => [
            'is-ml' => true,
        ],
        'slug' => [
            'is-ml' => true,
        ],
        'description' => [
            'is-ml' => true,
        ],
        'media_path' => [],
    ];

    protected $mongoRelation = [
        'articles' => [
            'type' => 'EmbedsMany',
            'mode' => 'classic',
            'model' => MiniArticle::class,
            'modelTarget' => Article::class,
            'methodOnTarget' => 'categories',
            'modelOnTarget' => MiniCategory::class,
        ],
    ];

    public function articles()
    {
        return $this->embedsMany(MiniArticle::class);
    }

    /**
     * The source of MiniCategory::img_path.
     *
     * AutoSync fills a mini model from the request, then from the source attribute with the same
     * name. A category stores its image as media_path, so this accessor is the one place where the
     * projection field is mapped. It is read on creation, on every synchronous update and by the
     * queued SyncTargetJob, which rebuilds the mini model from the stored document.
     */
    public function getImgPathAttribute(): ?string
    {
        return $this->media_path;
    }
}
