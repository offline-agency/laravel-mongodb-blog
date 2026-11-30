<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
            <tr>
                <th scope="col">Name</th>
                <th scope="col">Head</th>
                <th scope="col">Embedded authors</th>
                <th scope="col" class="text-end">Actions</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($desks as $desk)
                @php($stored = $desk->getAttributes())
                <tr wire:key="desk-{{ $desk->id }}">
                    <td>{{ $desk->name }}</td>
                    <td>{{ $stored['head']['name'] ?? '—' }}</td>
                    <td>{{ count($stored['authors'] ?? []) }}</td>
                    <td class="text-end text-nowrap">
                        <a href="{{ route('admin.desk-edit', ['id' => $desk->id]) }}" class="btn btn-sm btn-outline-primary"><i class="fas fa-pen"></i> Edit</a>
                        <button type="button" class="btn btn-sm btn-outline-danger"
                                wire:click="delete('{{ $desk->id }}')"
                                wire:confirm="Delete this desk and clear it from its authors?">
                            <i class="fas fa-trash"></i> Delete
                        </button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-center text-secondary py-4">No desks yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-white">{{ $desks->links() }}</div>
</div>
