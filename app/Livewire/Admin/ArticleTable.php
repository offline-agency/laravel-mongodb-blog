<?php

namespace App\Livewire\Admin;

use App\Models\Article;
use App\Services\ArticleWriter;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The article list: quick rename (a partial updateWithSync) and delete (destroyWithSync).
 */
class ArticleTable extends Component
{
    use WithPagination;

    public ?string $renamingId = null;

    public string $newTitle = '';

    public function startRename(string $id): void
    {
        $this->renamingId = $id;
        $this->newTitle = getTranslatedContent(Article::findOrFail($id)->title);
        $this->resetValidation();
    }

    public function cancelRename(): void
    {
        $this->reset('renamingId', 'newTitle');
    }

    public function saveRename(ArticleWriter $writer): void
    {
        $this->validate(['newTitle' => ['required', 'string', 'max:200']]);

        $article = $writer->rename(Article::findOrFail($this->renamingId), $this->newTitle);

        session()->flash('status', 'Renamed to "'.getTranslatedContent($article->title).'": the copies in its categories were updated by a partial request.');
        $this->cancelRename();
    }

    public function delete(string $id, ArticleWriter $writer): void
    {
        $article = Article::findOrFail($id);
        $title = getTranslatedContent($article->title);

        $writer->delete($article);

        session()->flash('status', 'Article "'.$title.'" deleted and removed from its categories.');
    }

    public function render()
    {
        return view('livewire.admin.article-table', [
            'articles' => Article::orderBy('publication_date', 'desc')
                ->orderBy('autoincrement_id', 'desc')
                ->simplePaginate(10),
        ]);
    }
}
