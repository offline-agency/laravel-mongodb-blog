<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
            <tr>
                <th scope="col">#</th>
                <th scope="col">Title</th>
                <th scope="col">Categories</th>
                <th scope="col">Published</th>
                <th scope="col" class="text-end">Actions</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($articles as $article)
                <tr wire:key="article-{{ $article->id }}">
                    <td class="text-secondary">{{ $article->autoincrement_id }}</td>
                    <td>
                        @if ($renamingId === (string) $article->id)
                            <form wire:submit="saveRename" class="d-flex gap-2">
                                <input type="text" wire:model="newTitle" aria-label="New title"
                                       class="form-control form-control-sm @error('newTitle') is-invalid @enderror" autofocus>
                                <button type="submit" class="btn btn-sm btn-primary">Save</button>
                                <button type="button" class="btn btn-sm btn-link" wire:click="cancelRename">Cancel</button>
                            </form>
                            @error('newTitle') <div class="small text-danger">{{ $message }}</div> @enderror
                        @else
                            <a href="{{ route('article-detail', [getTranslatedContent($article->slug)]) }}" target="_blank" rel="noopener">@ml($article->title)</a>
                        @endif
                    </td>
                    <td>
                        @foreach ($article->categories as $category)
                            <span class="badge text-bg-light border">@ml($category->name)</span>
                        @endforeach
                    </td>
                    <td class="small text-nowrap">{{ formatDate($article->publication_date) }}</td>
                    <td class="text-end text-nowrap">
                        <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="startRename('{{ $article->id }}')" title="Partial update: only the title">
                            <i class="fas fa-i-cursor"></i> Rename
                        </button>
                        <a href="{{ route('admin.article-edit', ['id' => $article->id]) }}" class="btn btn-sm btn-outline-primary">
                            <i class="fas fa-pen"></i> Edit
                        </a>
                        <button type="button" class="btn btn-sm btn-outline-danger"
                                wire:click="delete('{{ $article->id }}')"
                                wire:confirm="Delete this article, remove it from its categories and delete its comments?">
                            <i class="fas fa-trash"></i> Delete
                        </button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-secondary py-4">No articles yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-white">{{ $articles->links() }}</div>
</div>
