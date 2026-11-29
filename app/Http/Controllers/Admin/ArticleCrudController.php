<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ArticleRequest;
use App\Models\Article;
use App\Services\ArticleWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * The admin article screens. The forms are Livewire components (App\Livewire\Admin);
 * the POST actions below accept the same fields for plain HTML form submissions.
 */
class ArticleCrudController extends Controller
{
    public function __construct(private readonly ArticleWriter $writer) {}

    public function index(): View
    {
        return view('admin.articles.index');
    }

    public function create(): View
    {
        return view('admin.articles.create');
    }

    public function store(ArticleRequest $request): RedirectResponse
    {
        $article = $this->writer->create($request->article());

        return redirect()->route('admin.article-index')
            ->with('status', 'Article "'.getTranslatedContent($article->title).'" created.');
    }

    public function edit(string $id): View
    {
        return view('admin.articles.edit', ['article' => Article::findOrFail($id)]);
    }

    public function update(ArticleRequest $request, string $id): RedirectResponse
    {
        $article = $this->writer->update(Article::findOrFail($id), $request->article());

        return redirect()->route('admin.article-index')
            ->with('status', 'Article "'.getTranslatedContent($article->title).'" updated.');
    }

    public function destroy(string $id): RedirectResponse
    {
        $this->writer->delete(Article::findOrFail($id));

        return redirect()->route('admin.article-index')->with('status', 'Article deleted.');
    }
}
