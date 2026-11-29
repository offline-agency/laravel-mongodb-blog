<?php

namespace App\Livewire\Admin;

use App\Models\Article;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use MongoDB\BSON\ObjectId;

/**
 * Shows the two persisted copies of the article-category link, read straight from MongoDB:
 * Article.categories (MiniCategory) and, in each linked category, Category.articles (MiniArticle).
 */
class ProjectionInspector extends Component
{
    public string $articleId;

    public function render()
    {
        $database = DB::connection('mongodb')->getDatabase();
        $typeMap = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];
        $id = new ObjectId($this->articleId);

        $article = $database->selectCollection('articles')->findOne(['_id' => $id], [
            'projection' => ['title' => 1, 'categories' => 1],
        ] + $typeMap);

        // every category that holds a copy of this article, linked or not (drift shows up here)
        $copies = $database->selectCollection('categories')->find(
            ['articles.ref_id' => ['$in' => [$this->articleId, $id]]],
            ['projection' => ['name' => 1, 'articles' => ['$elemMatch' => ['ref_id' => ['$in' => [$this->articleId, $id]]]]]] + $typeMap,
        )->toArray();

        return view('livewire.admin.projection-inspector', [
            'article' => $article,
            'copies' => $copies,
            'linkedIds' => array_map(fn (array $mini) => (string) $mini['ref_id'], $article['categories'] ?? []),
            'json' => fn (mixed $value) => json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }
}
