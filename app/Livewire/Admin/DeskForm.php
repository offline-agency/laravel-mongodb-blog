<?php

namespace App\Livewire\Admin;

use App\Http\Requests\NewsroomRules;
use App\Models\Author;
use App\Models\Desk;
use App\Services\DeskWriter;
use Livewire\Component;
use OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException;

class DeskForm extends Component
{
    public ?string $deskId = null;

    public string $name = '';

    public string $description = '';

    public string $head_id = '';

    public function mount(?string $deskId = null): void
    {
        $this->deskId = $deskId;

        if ($deskId !== null) {
            $desk = Desk::findOrFail($deskId);
            $this->name = (string) $desk->name;
            $this->description = (string) $desk->description;
            $this->head_id = (string) ($desk->getAttributes()['head']['ref_id'] ?? '');
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return NewsroomRules::desk($this->deskId);
    }

    public function save(DeskWriter $writer)
    {
        $this->validate();

        $input = [
            'name' => $this->name,
            'description' => $this->description,
            'head_id' => $this->head_id === '' ? null : $this->head_id,
        ];

        try {
            $desk = $this->deskId === null
                ? $writer->create($input)
                : $writer->update(Desk::findOrFail($this->deskId), $input);
        } catch (MongoAutoSyncException $exception) {
            $this->addError('sync', $exception->getMessage());

            return null;
        }

        session()->flash('status', sprintf('Desk "%s" %s.', $desk->name, $this->deskId === null ? 'created' : 'updated, and its copy in every member too'));

        return $this->redirectRoute('admin.desk-index');
    }

    public function render()
    {
        return view('livewire.admin.desk-form', ['authors' => Author::orderBy('name')->get()]);
    }
}
