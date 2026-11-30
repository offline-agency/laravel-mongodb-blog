<div class="card border-0 shadow-sm" data-inspector>
    <div class="card-header bg-white d-flex align-items-center">
        <h2 class="h6 mb-0">Stored documents</h2>
        <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" wire:click="$refresh">
            <i class="fas fa-rotate"></i> Reload from MongoDB
        </button>
    </div>
    <div class="card-body">
        @foreach ($fields as $field)
            <h3 class="h6"><code>{{ $type === 'author' ? 'authors' : 'desks' }}.{{ $field }}</code></h3>
            <pre class="projection bg-body-tertiary border rounded p-2 mb-3">{{ $json($document[$field] ?? null) }}</pre>
        @endforeach

        @if ($type === 'author')
            <h3 class="h6"><code>author_profiles</code> (HasOne)</h3>
            <pre class="projection bg-body-tertiary border rounded p-2 mb-3">{{ $json($profile ? ['_id' => (string) $profile['_id'], 'author_id' => $profile['author_id'], 'bio' => $profile['bio'] ?? null] : null) }}</pre>
        @endif

        <h3 class="h6">Copies of this {{ $type }} on the other side</h3>
        @forelse ($copies as $copy)
            <div class="mb-2">
                <span class="badge {{ $copy['linked'] ? 'text-bg-success' : 'text-bg-warning' }}">{{ $copy['linked'] ? 'linked' : 'stale copy' }}</span>
                {{ $copy['owner'] }} <code>.{{ $copy['field'] }}</code>
            </div>
        @empty
            <p class="small text-secondary mb-0">No document holds a copy of this {{ $type }}.</p>
        @endforelse
    </div>
</div>
