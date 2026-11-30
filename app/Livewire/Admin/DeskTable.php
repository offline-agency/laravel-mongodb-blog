<?php

namespace App\Livewire\Admin;

use App\Models\Desk;
use App\Services\DeskWriter;
use Livewire\Component;
use Livewire\WithPagination;

class DeskTable extends Component
{
    use WithPagination;

    public function delete(string $id, DeskWriter $writer): void
    {
        $desk = Desk::findOrFail($id);
        $members = count($desk->authors ?? []);
        $writer->delete($desk);

        session()->flash('status', sprintf('Desk "%s" deleted and cleared from %d author(s).', $desk->name, $members));
    }

    public function render()
    {
        return view('livewire.admin.desk-table', ['desks' => Desk::orderBy('name')->simplePaginate(10)]);
    }
}
