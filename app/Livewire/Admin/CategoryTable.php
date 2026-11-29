<?php

namespace App\Livewire\Admin;

use App\Models\Category;
use App\Services\CategoryWriter;
use Livewire\Component;
use Livewire\WithPagination;

class CategoryTable extends Component
{
    use WithPagination;

    public function delete(string $id, CategoryWriter $writer): void
    {
        $category = Category::findOrFail($id);
        $name = getTranslatedContent($category->name);
        $linked = count($category->articles ?? []);

        $writer->delete($category);

        session()->flash('status', sprintf('Category "%s" deleted and removed from %d article(s).', $name, $linked));
    }

    public function render()
    {
        return view('livewire.admin.category-table', [
            'categories' => Category::orderBy('name.'.cl())->simplePaginate(10),
        ]);
    }
}
