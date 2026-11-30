<form wire:submit="save" class="card border-0 shadow-sm" style="max-width: 48rem">
    <div class="card-body">
        @error('sync') <div class="alert alert-danger">{{ $message }}</div> @enderror
        <div class="row g-3 mb-3">
            <div class="col-md-6">
                <label for="name" class="form-label">Name</label>
                <input id="name" type="text" wire:model="name" class="form-control @error('name') is-invalid @enderror">
                @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            <div class="col-md-6">
                <label for="desk_id" class="form-label">Desk <span class="badge text-bg-light">EmbedsOne &rarr; Desk.authors (EmbedsMany)</span></label>
                <select id="desk_id" wire:model="desk_id" class="form-select @error('desk_id') is-invalid @enderror">
                    <option value="">No desk</option>
                    @foreach ($desks as $desk)
                        <option value="{{ $desk->id }}">{{ $desk->name }}</option>
                    @endforeach
                </select>
                @error('desk_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
        </div>

        <div class="mb-3">
            <label for="website" class="form-label">Website <span class="badge text-bg-light">EmbedsOne, no target</span></label>
            <input id="website" type="url" wire:model="website" placeholder="https://" class="form-control @error('website') is-invalid @enderror">
            @error('website') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>

        <fieldset class="mb-3">
            <legend class="form-label fs-6">Links <span class="badge text-bg-light">EmbedsMany, no target</span></legend>
            @foreach ($links as $i => $link)
                <div class="row g-2 mb-2" wire:key="link-{{ $i }}">
                    <div class="col-4">
                        <input type="text" wire:model="links.{{ $i }}.label" placeholder="Label" aria-label="Link label" class="form-control @error('links.'.$i.'.label') is-invalid @enderror">
                        @error('links.'.$i.'.label') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>
                    <div class="col">
                        <input type="url" wire:model="links.{{ $i }}.url" placeholder="https://" aria-label="Link URL" class="form-control @error('links.'.$i.'.url') is-invalid @enderror">
                        @error('links.'.$i.'.url') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-auto">
                        <button type="button" class="btn btn-outline-danger" wire:click="removeLink({{ $i }})" aria-label="Remove link"><i class="fas fa-xmark"></i></button>
                    </div>
                </div>
            @endforeach
            @error('links') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
            <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="addLink"><i class="fas fa-plus"></i> Add link</button>
        </fieldset>

        <div class="mb-0">
            <label for="bio" class="form-label">Bio <span class="badge text-bg-light">HasOne &rarr; author_profiles</span></label>
            <textarea id="bio" wire:model="bio" rows="3" class="form-control @error('bio') is-invalid @enderror"></textarea>
            @error('bio') <div class="invalid-feedback">{{ $message }}</div> @enderror
            <div class="form-text">Stored in its own <code>author_profiles</code> document, referenced by <code>author_id</code>. The desk an author heads is chosen on the desk.</div>
        </div>
    </div>
    <div class="card-footer bg-white d-flex gap-2">
        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">{{ $authorId ? 'Save changes' : 'Create author' }}</button>
        <a href="{{ route('admin.author-index') }}" class="btn btn-link">Cancel</a>
    </div>
</form>
