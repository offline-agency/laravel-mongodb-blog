@extends('layouts.blog')

@section('title', 'Authors')

@section('header')
    @include('partial.masthead', [
        'image' => asset('images/home-bg.jpg'),
        'title' => 'Authors',
        'subtitle' => 'The people who write this blog',
    ])
@endsection

@section('content')
    <div class="container px-4 px-lg-5">
        <div class="row gx-4 gx-lg-5 justify-content-center">
            <div class="col-md-10 col-lg-8 col-xl-7">
                {{-- one query: the desk is the copy embedded in each author --}}
                @forelse($authors as $author)
                    @php($stored = $author->getAttributes())
                    <div class="post-preview">
                        <a href="{{ route('author-detail', [$author->slug]) }}">
                            <h2 class="post-title">{{ $author->name }}</h2>
                        </a>
                        <p class="post-meta">
                            @if ($stored['desk']['name'] ?? null)
                                <a href="{{ route('newsroom') }}#{{ $stored['desk']['slug'] }}">{{ $stored['desk']['name'] }}</a>
                            @else
                                Not on a desk yet
                            @endif
                            @if ($stored['headed_desk']['name'] ?? null)
                                &middot; head of the desk
                            @endif
                        </p>
                    </div>
                    <hr class="my-4">
                @empty
                    <p class="text-muted">No authors yet.</p>
                @endforelse
            </div>
        </div>
    </div>
@endsection
