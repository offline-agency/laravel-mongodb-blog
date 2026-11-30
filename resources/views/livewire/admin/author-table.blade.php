<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
            <tr>
                <th scope="col">Name</th>
                <th scope="col">Desk</th>
                <th scope="col">Heads</th>
                <th scope="col">Links</th>
                <th scope="col" class="text-end">Actions</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($authors as $author)
                @php($stored = $author->getAttributes())
                <tr wire:key="author-{{ $author->id }}">
                    <td>{{ $author->name }}</td>
                    <td>{{ $stored['desk']['name'] ?? '—' }}</td>
                    <td>{{ $stored['headed_desk']['name'] ?? '—' }}</td>
                    <td>{{ count($stored['links'] ?? []) + (($stored['website']['url'] ?? null) ? 1 : 0) }}</td>
                    <td class="text-end text-nowrap">
                        <a href="{{ route('admin.author-edit', ['id' => $author->id]) }}" class="btn btn-sm btn-outline-primary"><i class="fas fa-pen"></i> Edit</a>
                        <button type="button" class="btn btn-sm btn-outline-danger"
                                wire:click="delete('{{ $author->id }}')"
                                wire:confirm="Delete this author, its profile and its copies in the desks?">
                            <i class="fas fa-trash"></i> Delete
                        </button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-secondary py-4">No authors yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-white">{{ $authors->links() }}</div>
</div>
