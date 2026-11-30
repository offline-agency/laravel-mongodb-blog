@extends('layouts.backend')

@section('title', $document['title'].' · Docs')

@section('content')
    <div class="d-flex flex-wrap align-items-center gap-3 mb-4">
        <h1 class="h3 mb-0 me-auto">Docs</h1>
        <nav aria-label="Documents">
            <ul class="nav nav-pills">
                @foreach ($pages as $slug => $entry)
                    <li class="nav-item">
                        <a class="nav-link {{ $slug === $page ? 'active' : '' }}" href="{{ route('admin.docs', $slug) }}" @if ($slug === $page) aria-current="page" @endif>{{ $entry['title'] }}</a>
                    </li>
                @endforeach
            </ul>
        </nav>
    </div>

    <div class="row g-4">
        @if (count($document['toc']) > 1)
            <div class="col-xl-3 order-xl-2">
                <nav class="docs-toc card border-0 shadow-sm" aria-label="On this page">
                    <div class="card-body">
                        <h2 class="h6">On this page</h2>
                        <ul class="list-unstyled small mb-0">
                            @foreach ($document['toc'] as $entry)
                                <li><a href="#{{ $entry['id'] }}">{{ $entry['title'] }}</a></li>
                            @endforeach
                        </ul>
                    </div>
                </nav>
            </div>
        @endif
        <div class="{{ count($document['toc']) > 1 ? 'col-xl-9' : 'col-12' }}">
            <article class="docs-body card border-0 shadow-sm">
                <div class="card-body p-4 p-lg-5">
                    {!! $document['html'] !!}
                </div>
            </article>
        </div>
    </div>
@endsection
