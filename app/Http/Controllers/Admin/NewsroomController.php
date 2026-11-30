<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Author;
use App\Models\Desk;
use Illuminate\View\View;

/**
 * The newsroom admin screens. The forms and lists are Livewire components (App\Livewire\Admin).
 */
class NewsroomController extends Controller
{
    public function authors(): View
    {
        return view('admin.authors.index');
    }

    public function createAuthor(): View
    {
        return view('admin.authors.form', ['author' => null]);
    }

    public function editAuthor(string $id): View
    {
        return view('admin.authors.form', ['author' => Author::findOrFail($id)]);
    }

    public function desks(): View
    {
        return view('admin.desks.index');
    }

    public function createDesk(): View
    {
        return view('admin.desks.form', ['desk' => null]);
    }

    public function editDesk(string $id): View
    {
        return view('admin.desks.form', ['desk' => Desk::findOrFail($id)]);
    }
}
