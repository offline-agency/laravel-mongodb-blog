<?php

namespace App\Livewire\Admin;

use App\Http\Requests\ArticleRules;
use App\Http\Requests\CategoryRequest;
use App\Models\Category;
use App\Services\CategoryWriter;
use App\Support\BlogImages;
use Livewire\Component;
use OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException;

class CategoryForm extends Component
{
    public ?string $categoryId = null;

    public string $name = '';

    public string $description = '';

    public string $media_path = '';

    public function mount(?string $categoryId = null): void
    {
        $this->categoryId = $categoryId;
        $this->media_path = BlogImages::all()[0] ?? '';

        if ($categoryId !== null) {
            $category = Category::findOrFail($categoryId);
            $this->name = getTranslatedContent($category->name);
            $this->description = getTranslatedContent($category->description);
            $this->media_path = (string) $category->media_path;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $rules = ArticleRules::categoryRules();
        $rules['name'][] = CategoryRequest::uniqueSlug($this->categoryId);

        return $rules;
    }

    public function save(CategoryWriter $writer)
    {
        /** @var array{name: string, description: string, media_path: string} $input */
        $input = $this->validate();

        try {
            $category = $this->categoryId === null
                ? $writer->create($input)
                : $writer->update(Category::findOrFail($this->categoryId), $input);
        } catch (MongoAutoSyncException $exception) {
            $this->addError('sync', $exception->getMessage());

            return null;
        }

        session()->flash('status', sprintf(
            'Category "%s" %s.',
            getTranslatedContent($category->name),
            $this->categoryId === null ? 'created' : 'updated, and its copy in every linked article too',
        ));

        return $this->redirectRoute('admin.category-index');
    }

    public function render()
    {
        return view('livewire.admin.category-form', ['images' => BlogImages::all()]);
    }
}
