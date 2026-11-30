<?php

namespace App\Livewire\Admin;

use App\Http\Requests\NewsroomRules;
use App\Models\Author;
use App\Models\Desk;
use App\Services\AuthorWriter;
use Livewire\Component;
use OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException;

class AuthorForm extends Component
{
    public ?string $authorId = null;

    public string $name = '';

    public string $desk_id = '';

    public string $website = '';

    /** @var list<array{label: string, url: string}> */
    public array $links = [];

    public string $bio = '';

    public function mount(?string $authorId = null): void
    {
        $this->authorId = $authorId;

        if ($authorId !== null) {
            $author = Author::findOrFail($authorId);
            $stored = $author->getAttributes();
            $this->name = (string) $author->name;
            $this->desk_id = (string) ($stored['desk']['ref_id'] ?? '');
            $this->website = (string) ($stored['website']['url'] ?? '');
            $this->links = array_map(fn (array $link) => ['label' => (string) $link['label'], 'url' => (string) $link['url']], $stored['links'] ?? []);
            $this->bio = (string) $author->profile()->first()?->bio;
        }
    }

    public function addLink(): void
    {
        $this->links[] = ['label' => '', 'url' => ''];
    }

    public function removeLink(int $index): void
    {
        unset($this->links[$index]);
        $this->links = array_values($this->links);
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return NewsroomRules::author($this->authorId);
    }

    public function save(AuthorWriter $writer)
    {
        $this->validate();

        $input = [
            'name' => $this->name,
            'desk_id' => $this->desk_id === '' ? null : $this->desk_id,
            'website' => $this->website,
            'links' => $this->links,
            'bio' => $this->bio,
        ];

        try {
            $author = $this->authorId === null
                ? $writer->create($input)
                : $writer->update(Author::findOrFail($this->authorId), $input);
        } catch (MongoAutoSyncException $exception) {
            $this->addError('sync', $exception->getMessage());

            return null;
        }

        session()->flash('status', sprintf('Author "%s" %s.', $author->name, $this->authorId === null ? 'created' : 'updated, and its copy in its desk too'));

        return $this->redirectRoute('admin.author-index');
    }

    public function render()
    {
        return view('livewire.admin.author-form', ['desks' => Desk::orderBy('name')->get()]);
    }
}
