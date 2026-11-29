<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\CategoryRequest;
use App\Models\Category;
use App\Services\CategoryWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * The admin category screens. The forms are Livewire components (App\Livewire\Admin);
 * the POST actions below accept the same fields for plain HTML form submissions.
 */
class CategoryCrudController extends Controller
{
    public function __construct(private readonly CategoryWriter $writer) {}

    public function index(): View
    {
        return view('admin.categories.index');
    }

    public function create(): View
    {
        return view('admin.categories.create');
    }

    public function store(CategoryRequest $request): RedirectResponse
    {
        $category = $this->writer->create($request->category());

        return redirect()->route('admin.category-index')
            ->with('status', 'Category "'.getTranslatedContent($category->name).'" created.');
    }

    public function edit(string $id): View
    {
        return view('admin.categories.edit', ['category' => Category::findOrFail($id)]);
    }

    public function update(CategoryRequest $request, string $id): RedirectResponse
    {
        $category = $this->writer->update(Category::findOrFail($id), $request->category());

        return redirect()->route('admin.category-index')
            ->with('status', 'Category "'.getTranslatedContent($category->name).'" updated.');
    }

    public function destroy(string $id): RedirectResponse
    {
        $this->writer->delete(Category::findOrFail($id));

        return redirect()->route('admin.category-index')->with('status', 'Category deleted.');
    }
}
