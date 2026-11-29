<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * An article document. It embeds a MiniCategory copy of each of its categories and
 * references its comments by article_id.
 *
 * @property string $id
 * @property array<string, string> $title
 * @property array<string, string> $excerpt
 * @property array<string, string> $content
 * @property int $autoincrement_id
 * @property \Carbon\CarbonInterface|null $publication_date
 * @property array<string, string> $slug
 * @property string|null $author
 * @property string|null $media_path
 * @property mixed $categories
 * @property \Illuminate\Database\Eloquent\Collection<int, Comment> $comments
 */
class Article extends MDModel
{
    protected $table = 'articles';

    protected $items = [
        'title' => [
            'is-ml' => true,
            'is-editable' => true,
        ],
        'excerpt' => [
            'is-ml' => true,
        ],
        'content' => [
            'is-ml' => true,
        ],
        'autoincrement_id' => [
            'is-editable' => false,
        ],
        'publication_date' => [
            'is-md' => true,
        ],
        'slug' => [
            'is-ml' => true,
        ],
        'author' => [],
        'media_path' => [],
    ];

    protected $mongoRelation = [
        'categories' => [
            'type' => 'EmbedsMany',
            'mode' => 'classic',
            'model' => MiniCategory::class,
            'modelTarget' => Category::class,
            'methodOnTarget' => 'articles',
            'modelOnTarget' => MiniArticle::class,
        ],
        'comments' => [
            'type' => 'HasMany',
            'model' => Comment::class,
            'has-target' => false,
            'foreignKey' => 'article_id',
            'onParentDelete' => 'delete',
        ],
    ];

    public function categories()
    {
        return $this->embedsMany(MiniCategory::class);
    }

    public function comments()
    {
        return $this->hasMany(Comment::class, 'article_id');
    }
}
