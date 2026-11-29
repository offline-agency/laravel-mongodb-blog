<?php

namespace App\Livewire;

use App\Models\Article;
use App\Services\ArticleWriter;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

/**
 * Reader comments: a HasMany referenced relationship written with a partial updateWithSync().
 */
class CommentForm extends Component
{
    public string $articleId;

    public string $author = '';

    public string $body = '';

    public function save(ArticleWriter $writer): void
    {
        $this->validate([
            'author' => ['required', 'string', 'max:60'],
            'body' => ['required', 'string', 'max:1000'],
        ]);

        $key = 'comment:'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->addError('body', 'Too many comments, try again in a minute.');

            return;
        }
        RateLimiter::hit($key, 60);

        $writer->addComment(Article::findOrFail($this->articleId), $this->author, $this->body);

        $this->reset('body');
        session()->flash('comment-status', 'Thanks, your comment is published.');
    }

    public function render()
    {
        return view('livewire.comment-form', [
            'comments' => Article::findOrFail($this->articleId)->comments()->orderBy('created_at')->get(),
        ]);
    }
}
