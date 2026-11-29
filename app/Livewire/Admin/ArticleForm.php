<?php

namespace App\Livewire\Admin;

use App\Http\Requests\ArticleRules;
use App\Models\Article;
use App\Models\Category;
use App\Services\ArticleWriter;
use App\Support\BlogImages;
use Carbon\CarbonImmutable;
use Livewire\Component;
use OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException;

/**
 * Create and edit an article: storeWithSync() / updateWithSync() with the categories resolved on the server.
 */
class ArticleForm extends Component
{
    public ?string $articleId = null;

    public string $title = '';

    public string $excerpt = '';

    public string $content = '';

    public string $author = '';

    public string $media_path = '';

    public string $publication_date = '';

    /** @var list<string> */
    public array $category_ids = [];

    /** Demonstrates the 'sync_targets' => false option of laravel-mongo-auto-sync 4.0. */
    public bool $skipTargetSync = false;

    public function mount(?string $articleId = null): void
    {
        $this->articleId = $articleId;
        $this->media_path = BlogImages::all()[0] ?? '';
        $this->publication_date = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i');

        if ($articleId === null) {
            $this->author = (string) auth()->user()?->name;

            return;
        }

        $article = Article::findOrFail($articleId);
        $this->title = getTranslatedContent($article->title);
        $this->excerpt = getTranslatedContent($article->excerpt);
        $this->content = getTranslatedContent($article->content);
        $this->author = (string) $article->author;
        $this->media_path = (string) $article->media_path;
        $this->publication_date = $article->publication_date?->format('Y-m-d\TH:i') ?? $this->publication_date;
        $this->category_ids = $article->categories->map(fn ($mini) => (string) $mini->ref_id)->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return ArticleRules::rules();
    }

    public function save(ArticleWriter $writer)
    {
        /** @var array{title: string, excerpt: string, content: string, author: string, media_path: string, publication_date: string, category_ids: list<string>} $input */
        $input = $this->validate();

        try {
            $article = $this->articleId === null
                ? $writer->create($input, ! $this->skipTargetSync)
                : $writer->update(Article::findOrFail($this->articleId), $input, ! $this->skipTargetSync);
        } catch (MongoAutoSyncException $exception) {
            $this->addError('sync', $exception->getMessage());

            return null;
        }

        session()->flash('status', sprintf(
            'Article "%s" %s%s.',
            getTranslatedContent($article->title),
            $this->articleId === null ? 'created' : 'updated',
            $this->skipTargetSync ? ' without syncing its categories: open Sync health to see the drift' : '',
        ));

        return $this->redirectRoute('admin.article-index');
    }

    public function render()
    {
        return view('livewire.admin.article-form', [
            'categories' => Category::orderBy('name.'.cl())->get(),
            'images' => BlogImages::all(),
        ]);
    }
}
