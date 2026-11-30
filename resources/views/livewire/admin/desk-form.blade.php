<form wire:submit="save" class="card border-0 shadow-sm" style="max-width: 48rem">
    <div class="card-body">
        @error('sync') <div class="alert alert-danger">{{ $message }}</div> @enderror
        <div class="mb-3">
            <label for="name" class="form-label">Name</label>
            <input id="name" type="text" wire:model="name" class="form-control @error('name') is-invalid @enderror">
            @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="mb-3">
            <label for="description" class="form-label">Description</label>
            <textarea id="description" wire:model="description" rows="3" class="form-control @error('description') is-invalid @enderror"></textarea>
            @error('description') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="mb-0">
            <label for="head_id" class="form-label">Head <span class="badge text-bg-light">EmbedsOne &harr; Author.headed_desk (EmbedsOne)</span></label>
            <select id="head_id" wire:model="head_id" class="form-select @error('head_id') is-invalid @enderror">
                <option value="">No head</option>
                @foreach ($authors as $author)
                    <option value="{{ $author->id }}">{{ $author->name }}</option>
                @endforeach
            </select>
            @error('head_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
            <div class="form-text">
                One-to-one: an author heads at most one desk. The members (<code>Desk.authors</code>) join from the author form.
                @if ($deskId) A partial <code>updateWithSync()</code> copies the new name into every member. @endif
            </div>
        </div>
    </div>
    <div class="card-footer bg-white d-flex gap-2">
        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">{{ $deskId ? 'Save changes' : 'Create desk' }}</button>
        <a href="{{ route('admin.desk-index') }}" class="btn btn-link">Cancel</a>
    </div>
</form>
