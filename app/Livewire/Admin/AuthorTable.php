<?php

namespace App\Livewire\Admin;

use App\Models\Author;
use App\Services\AuthorWriter;
use Livewire\Component;
use Livewire\WithPagination;

class AuthorTable extends Component
{
    use WithPagination;

    public function delete(string $id, AuthorWriter $writer): void
    {
        $author = Author::findOrFail($id);
        $writer->delete($author);

        session()->flash('status', sprintf('Author "%s" deleted, with its profile and its copies in the desks.', $author->name));
    }

    public function render()
    {
        return view('livewire.admin.author-table', ['authors' => Author::orderBy('name')->simplePaginate(10)]);
    }
}
