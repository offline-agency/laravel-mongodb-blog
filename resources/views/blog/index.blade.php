@extends('layouts.blog')

@section('header')
    @include('partial.masthead', [
        'image' => asset('images/home-bg.jpg'),
        'title' => 'OA Clean Blog',
        'subtitle' => 'A Laravel and MongoDB demo by Offline Agency',
    ])
@endsection

@section('content')
    <div class="container px-4 px-lg-5">
        <div class="row gx-4 gx-lg-5 justify-content-center">
            <div class="col-md-10 col-lg-8 col-xl-7">
                <h2 class="h1 mb-4">Last articles</h2>
                @forelse($articles as $article)
                    @include('partial.post-preview')
                @empty
                    <p class="text-muted">No articles yet.</p>
                @endforelse
                {{ $articles->links() }}
            </div>
        </div>
    </div>
@endsection
