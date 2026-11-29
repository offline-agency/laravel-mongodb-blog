<div class="card border-0 shadow-sm" data-inspector>
    <div class="card-header bg-white d-flex align-items-center">
        <h2 class="h6 mb-0">Stored projections</h2>
        <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" wire:click="$refresh">
            <i class="fas fa-rotate"></i> Reload from MongoDB
        </button>
    </div>
    <div class="card-body">
        <p class="small text-secondary">
            Both views of the link, read straight from the database. Every copy carries the same <code>ref_id</code>.
        </p>

        <h3 class="h6"><code>articles</code> &rarr; <code>categories</code> (MiniCategory)</h3>
        <pre class="projection bg-body-tertiary border rounded p-2 mb-3" data-projection="article">{{ $json($article['categories'] ?? []) }}</pre>

        <h3 class="h6"><code>categories</code> &rarr; <code>articles</code> (MiniArticle, this article only)</h3>
        @forelse ($copies as $copy)
            @php($linked = in_array((string) $copy['_id'], $linkedIds, true))
            <div class="mb-2">
                <span class="badge {{ $linked ? 'text-bg-success' : 'text-bg-warning' }}">{{ $linked ? 'linked' : 'stale copy' }}</span>
                @ml($copy['name'])
                <span class="small text-secondary">title: <em>@ml($copy['articles'][0]['title'] ?? [])</em></span>
            </div>
        @empty
            <p class="small text-secondary mb-2">No category holds a copy of this article.</p>
        @endforelse
        @php($missing = array_diff($linkedIds, array_map(fn ($copy) => (string) $copy['_id'], $copies)))
        @foreach ($missing as $id)
            <div class="mb-2"><span class="badge text-bg-danger">missing copy</span> category <code>{{ $id }}</code> does not list this article</div>
        @endforeach
    </div>
</div>
