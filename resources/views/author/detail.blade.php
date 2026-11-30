@extends('layouts.blog')

@section('title', $author->name)

@section('header')
    @include('partial.masthead', [
        'image' => asset('images/home-bg.jpg'),
        'title' => $author->name,
        'subtitle' => ($stored['desk']['name'] ?? null) ? 'Member of '.$stored['desk']['name'] : 'Not on a desk yet',
        'class' => 'post-heading',
    ])
@endsection

@section('content')
    <article class="mb-4">
        <div class="container px-4 px-lg-5">
            <div class="row gx-4 gx-lg-5 justify-content-center">
                <div class="col-md-10 col-lg-8 col-xl-7">
                    {{-- HasOne: the profile is a separate author_profiles document --}}
                    @if ($profile?->bio)
                        <p class="lead">{{ $profile->bio }}</p>
                    @endif

                    {{-- EmbedsOne with EmbedsMany / EmbedsOne targets: the desk copies stored in the author --}}
                    <ul class="list-unstyled">
                        @if ($stored['desk']['name'] ?? null)
                            <li><i class="fas fa-fw fa-people-group me-2"></i><a href="{{ route('newsroom') }}#{{ $stored['desk']['slug'] }}">Member of {{ $stored['desk']['name'] }}</a></li>
                        @endif
                        @if ($stored['headed_desk']['name'] ?? null)
                            <li><i class="fas fa-fw fa-star me-2"></i><a href="{{ route('newsroom') }}#{{ $stored['headed_desk']['slug'] }}">Head of {{ $stored['headed_desk']['name'] }}</a></li>
                        @endif
                    </ul>

                    {{-- EmbedsOne and EmbedsMany without target: stored inside the author only --}}
                    @php($links = array_filter([$stored['website'] ?? null, ...($stored['links'] ?? [])], fn ($link) => is_array($link) && ($link['url'] ?? null)))
                    @if ($links !== [])
                        <h2 class="h5 mt-4">Links</h2>
                        <ul>
                            @foreach ($links as $link)
                                <li><a href="{{ $link['url'] }}" rel="noopener nofollow" target="_blank">{{ $link['label'] }}</a></li>
                            @endforeach
                        </ul>
                    @endif

                    <hr class="my-5">
                    <a href="{{ route('author-list') }}">&larr; All authors</a>
                </div>
            </div>
        </div>
    </article>
@endsection
