<form wire:submit="save" class="card border-0 shadow-sm">
    <div class="card-body">
        @error('sync') <div class="alert alert-danger">{{ $message }}</div> @enderror
        <div class="mb-3">
            <label for="title" class="form-label">Title</label>
            <input id="title" type="text" wire:model="title" class="form-control @error('title') is-invalid @enderror">
            @error('title') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="mb-3">
            <label for="excerpt" class="form-label">Excerpt</label>
            <textarea id="excerpt" wire:model="excerpt" rows="2" class="form-control @error('excerpt') is-invalid @enderror"></textarea>
            @error('excerpt') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="mb-3">
            <label for="content" class="form-label">Content</label>
            <textarea id="content" wire:model="content" rows="8" class="form-control @error('content') is-invalid @enderror"></textarea>
            @error('content') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <label for="author" class="form-label">Author</label>
                <input id="author" type="text" wire:model="author" class="form-control @error('author') is-invalid @enderror">
                @error('author') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            <div class="col-md-4">
                <label for="publication_date" class="form-label">Publication date (UTC)</label>
                <input id="publication_date" type="datetime-local" wire:model="publication_date" class="form-control @error('publication_date') is-invalid @enderror">
                @error('publication_date') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            <div class="col-md-4">
                <label for="media_path" class="form-label">Image</label>
                <select id="media_path" wire:model="media_path" class="form-select @error('media_path') is-invalid @enderror">
                    @foreach ($images as $image)
                        <option value="{{ $image }}">{{ $image }}</option>
                    @endforeach
                </select>
                @error('media_path') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
        </div>

        <fieldset class="mb-3">
            <legend class="form-label fs-6">Categories</legend>
            <div class="row row-cols-2 row-cols-lg-3 g-2 @error('category_ids') is-invalid @enderror">
                @forelse ($categories as $category)
                    <div class="col">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" wire:model="category_ids" value="{{ $category->id }}" id="category-{{ $category->id }}">
                            <label class="form-check-label" for="category-{{ $category->id }}">@ml($category->name)</label>
                        </div>
                    </div>
                @empty
                    <p class="text-secondary">Create a category first.</p>
                @endforelse
            </div>
            @error('category_ids') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
            @error('category_ids.*') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
        </fieldset>

        <div class="form-check mb-0">
            <input class="form-check-input" type="checkbox" wire:model="skipTargetSync" id="skipTargetSync">
            <label class="form-check-label" for="skipTargetSync">
                Save without syncing the categories <span class="text-secondary small">(<code>'sync_targets' =&gt; false</code>: the categories keep their old copy; repair it from Sync health)</span>
            </label>
        </div>
    </div>
    <div class="card-footer bg-white d-flex gap-2">
        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">
            <span wire:loading wire:target="save" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>
            {{ $articleId ? 'Save changes' : 'Create article' }}
        </button>
        <a href="{{ route('admin.article-index') }}" class="btn btn-link">Cancel</a>
    </div>
</form>
