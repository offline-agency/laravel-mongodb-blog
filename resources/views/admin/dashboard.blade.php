@extends('layouts.backend')

@section('content')
    <div class="d-flex flex-wrap align-items-center gap-2 mb-4">
        <h1 class="h3 mb-0 me-auto">Dashboard</h1>
        <a href="{{ route('admin.docs') }}" class="btn btn-outline-primary"><i class="fas fa-book me-1"></i> Read the docs</a>
    </div>

    <div class="row g-4 mb-4">
        @foreach ([
            ['Articles', $articles_counter, 'far fa-newspaper', 'primary', route('admin.article-index')],
            ['Categories', $categories_counter, 'fas fa-tag', 'success', route('admin.category-index')],
            ['Authors', $authors_counter, 'fas fa-user-pen', 'info', route('admin.author-index')],
            ['Desks', $desks_counter, 'fas fa-people-group', 'warning', route('admin.desk-index')],
        ] as [$label, $count, $icon, $color, $href])
            <div class="col-xl-3 col-sm-6">
                <div class="card border-0 border-start border-4 border-{{ $color }} shadow-sm h-100">
                    <div class="card-body d-flex align-items-center">
                        <div class="flex-grow-1">
                            <div class="small fw-semibold text-{{ $color }}-emphasis">{{ $label }}</div>
                            <div class="h4 mb-0" data-counter="{{ strtolower($label) }}">{{ $count }}</div>
                        </div>
                        <i class="{{ $icon }} fa-2x text-body-tertiary"></i>
                    </div>
                    <a href="{{ $href }}" class="stretched-link" aria-label="Open {{ $label }}"></a>
                </div>
            </div>
        @endforeach
    </div>

    <div class="row g-4 mb-4">
        <div class="col-xl-8">
            <section class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <h2 class="h5">Try it</h2>
                    <p class="small text-secondary">Each step changes one document and shows where its copies went.</p>
                    <ol class="dashboard-steps mb-0">
                        <li>
                            <a href="{{ route('admin.article-create') }}">Create an article</a> in two categories, then open it:
                            the <em>Stored projections</em> panel shows the copy in the article and the copy in each category.
                        </li>
                        <li>
                            <a href="{{ route('admin.article-index') }}">Rename an article</a> from the list. A partial request updates the title
                            in every category without resending the links.
                        </li>
                        <li>
                            Save an article with <em>Save without syncing the categories</em>, then open <a href="{{ route('admin.sync') }}">Sync health</a>:
                            the analysis finds the missing copy and <em>Repair</em> writes it.
                        </li>
                        <li>
                            <a href="{{ route('admin.desk-index') }}">Change the head of a desk</a>. The new head gets the desk, the previous one loses it
                            (one-to-one, <code>EmbedsOne</code> on both sides).
                        </li>
                        <li>
                            Read the result on the public site: <a href="{{ route('author-list') }}">authors</a> and the <a href="{{ route('newsroom') }}">newsroom</a>
                            are each served by one query on the embedded copies.
                        </li>
                    </ol>
                </div>
            </section>
        </div>

        <div class="col-xl-4">
            <section class="card border-0 shadow-sm h-100" data-dashboard-sync>
                <div class="card-body d-flex flex-column">
                    <h2 class="h5">Sync</h2>
                    <p class="mb-3">
                        <i class="fas {{ $backgroundSync ? 'fa-layer-group' : 'fa-bolt' }} me-1 text-primary"></i>
                        {{ $backgroundSync ? 'Background: copies are written by a queued SyncTargetJob.' : 'Synchronous: copies are written during the request.' }}
                    </p>
                    @if ($queue['readable'])
                        <p class="mb-3 small">
                            @if ($queue['pending'] + $queue['reserved'] > 0)
                                <span class="badge text-bg-primary me-1">{{ $queue['pending'] }}</span>
                                {{ $queue['pending'] }} sync {{ Str::plural('job', $queue['pending']) }} waiting on <code>{{ $queue['connection'] }}</code>, the oldest queued {{ $queue['oldest'] }}.
                            @else
                                The sync queue is empty.
                            @endif
                            @if ($queue['failed'] > 0)
                                <br><span class="text-danger">{{ $queue['failed'] }} failed {{ Str::plural('job', $queue['failed']) }}.</span>
                            @endif
                        </p>
                    @endif
                    <a href="{{ route('admin.sync') }}" class="btn btn-outline-primary mt-auto align-self-start">Open Sync health</a>
                </div>
            </section>
        </div>
    </div>

    <section class="card border-0 shadow-sm">
        <div class="card-body">
            <h2 class="h5">Where the copies live</h2>
            <div class="row g-4">
                <div class="col-lg-6">
                    <h3 class="h6">Blog</h3>
                    <ul class="small mb-0">
                        <li>An article embeds its categories, and each category embeds its articles (<code>EmbedsMany</code> on both sides).</li>
                        <li>Comments are separate documents, referenced by <code>article_id</code> (<code>HasMany</code>).</li>
                    </ul>
                </div>
                <div class="col-lg-6">
                    <h3 class="h6">Newsroom</h3>
                    <ul class="small mb-0">
                        <li>An author embeds its desk, and the desk embeds all its authors (<code>EmbedsOne</code> and <code>EmbedsMany</code>).</li>
                        <li>A desk embeds its head, and the head embeds the desk it leads (<code>EmbedsOne</code> on both sides).</li>
                        <li>Website and links live inside the author only; the bio is a separate profile document (<code>HasOne</code>).</li>
                    </ul>
                </div>
            </div>
            <p class="small text-secondary mt-3 mb-0">
                <a href="{{ route('admin.sync') }}">Sync health</a> lists every relationship and checks the copies on both sides.
                The <a href="{{ route('admin.docs') }}">docs</a> explain each relationship type, the benchmark and how releases work.
            </p>
        </div>
    </section>
@endsection
