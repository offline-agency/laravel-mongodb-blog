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
            <label for="media_path" class="form-label">Image</label>
            <select id="media_path" wire:model="media_path" class="form-select @error('media_path') is-invalid @enderror">
                @foreach ($images as $image)
                    <option value="{{ $image }}">{{ $image }}</option>
                @endforeach
            </select>
            @error('media_path') <div class="invalid-feedback">{{ $message }}</div> @enderror
            @if ($categoryId)
                <div class="form-text">A partial <code>updateWithSync()</code> copies the new name and image into every linked article.</div>
            @endif
        </div>
    </div>
    <div class="card-footer bg-white d-flex gap-2">
        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">{{ $categoryId ? 'Save changes' : 'Create category' }}</button>
        <a href="{{ route('admin.category-index') }}" class="btn btn-link">Cancel</a>
    </div>
</form>
