@extends('layouts.blog')

@section('title', getTranslatedContent($category->name))

@section('header')
    @include('partial.masthead', [
        'image' => asset('images/blog/'.$category->media_path),
        'title' => getTranslatedContent($category->name),
        'subtitle' => getTranslatedContent($category->description),
    ])
@endsection

@section('content')
    <div class="container px-4 px-lg-5">
        <div class="row gx-4 gx-lg-5 justify-content-center">
            <div class="col-md-10 col-lg-8 col-xl-7">
                <h2 class="h1 mb-4">Articles in this category</h2>
                @forelse($articles as $article)
                    @include('partial.post-preview')
                @empty
                    <p class="text-muted">No articles in this category yet.</p>
                @endforelse
                {{ $articles->links() }}
            </div>
        </div>
    </div>
@endsection
