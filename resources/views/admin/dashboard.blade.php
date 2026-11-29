@extends('layouts.backend')

@section('content')
    <h1 class="h3 mb-4">Dashboard</h1>

    <div class="row g-4 mb-4">
        @foreach ([
            ['Articles', $articles_counter, 'far fa-newspaper', 'primary', route('admin.article-index')],
            ['Categories', $categories_counter, 'fas fa-tag', 'success', route('admin.category-index')],
            ['Users', $users_counter, 'fas fa-user', 'info', null],
        ] as [$label, $count, $icon, $color, $href])
            <div class="col-xl-3 col-md-6">
                <div class="card border-0 border-start border-4 border-{{ $color }} shadow-sm h-100">
                    <div class="card-body d-flex align-items-center">
                        <div class="flex-grow-1">
                            <div class="text-uppercase small fw-bold text-{{ $color }}">{{ $label }}</div>
                            <div class="h4 mb-0" data-counter="{{ strtolower($label) }}">{{ $count }}</div>
                        </div>
                        <i class="{{ $icon }} fa-2x text-body-tertiary"></i>
                    </div>
                    @if ($href)
                        <a href="{{ $href }}" class="stretched-link" aria-label="Open {{ $label }}"></a>
                    @endif
                </div>
            </div>
        @endforeach
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <h2 class="h5">How this demo stores a link</h2>
            <p class="mb-2">
                Each article embeds a copy of its categories (<code>Article.categories</code>) and each category embeds a copy of its articles
                (<code>Category.articles</code>). <code>storeWithSync()</code>, <code>updateWithSync()</code> and <code>destroyWithSync()</code>
                keep both copies in step. Open an article to inspect the two documents.
            </p>
            <p class="mb-0 small text-secondary">
                Target sync: <strong>{{ config('laravel-mongo-auto-sync.use_background_sync') ? 'background (queued SyncTargetJob)' : 'synchronous' }}</strong>.
                <a href="{{ route('admin.sync') }}">Sync health</a> runs the package's maintenance commands.
            </p>
        </div>
    </div>
@endsection
