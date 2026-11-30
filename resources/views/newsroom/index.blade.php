@extends('layouts.blog')

@section('title', 'Newsroom')

@section('header')
    @include('partial.masthead', [
        'image' => asset('images/home-bg.jpg'),
        'title' => 'Newsroom',
        'subtitle' => 'Desks, their heads and their authors',
    ])
@endsection

@section('content')
    <div class="container px-4 px-lg-5">
        <div class="row gx-4 gx-lg-5 justify-content-center">
            <div class="col-md-10 col-lg-8 col-xl-7">
                {{-- one query: the head and the members are the copies embedded in each desk --}}
                @forelse($desks as $desk)
                    @php($stored = $desk->getAttributes())
                    <div class="post-preview" id="{{ $desk->slug }}">
                        <h2 class="post-title">{{ $desk->name }}</h2>
                        <h3 class="post-subtitle">{{ $desk->description }}</h3>
                        @if ($stored['head']['name'] ?? null)
                            <p class="post-meta mb-1">Head: <strong><a href="{{ route('author-detail', [$stored['head']['slug']]) }}">{{ $stored['head']['name'] }}</a></strong></p>
                        @endif
                        @php($members = array_filter($stored['authors'] ?? [], fn ($mini) => (string) $mini['ref_id'] !== (string) ($stored['head']['ref_id'] ?? '')))
                        <p class="post-meta">
                            @if ($members === [] && ! ($stored['head']['name'] ?? null))
                                No authors yet
                            @else
                                @foreach ($members as $member)<a href="{{ route('author-detail', [$member['slug']]) }}">{{ $member['name'] }}</a>@if (! $loop->last), @endif @endforeach
                            @endif
                        </p>
                    </div>
                    <hr class="my-4">
                @empty
                    <p class="text-muted">No desks yet.</p>
                @endforelse
            </div>
        </div>
    </div>
@endsection
