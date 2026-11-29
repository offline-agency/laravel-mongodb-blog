<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
            <tr>
                <th scope="col">Name</th>
                <th scope="col">Image</th>
                <th scope="col">Embedded articles</th>
                <th scope="col" class="text-end">Actions</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($categories as $category)
                <tr wire:key="category-{{ $category->id }}">
                    <td><a href="{{ route('category-detail', [getTranslatedContent($category->slug)]) }}" target="_blank" rel="noopener">@ml($category->name)</a></td>
                    <td class="small text-secondary">{{ $category->media_path }}</td>
                    <td>{{ count($category->articles ?? []) }}</td>
                    <td class="text-end text-nowrap">
                        <a href="{{ route('admin.category-edit', ['id' => $category->id]) }}" class="btn btn-sm btn-outline-primary"><i class="fas fa-pen"></i> Edit</a>
                        <button type="button" class="btn btn-sm btn-outline-danger"
                                wire:click="delete('{{ $category->id }}')"
                                wire:confirm="Delete this category and remove it from every linked article?">
                            <i class="fas fa-trash"></i> Delete
                        </button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-center text-secondary py-4">No categories yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-white">{{ $categories->links() }}</div>
</div>
