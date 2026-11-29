@extends('layouts.blog')

@section('title', 'Categories')

@section('header')
    @include('partial.masthead', [
        'image' => asset('images/home-bg.jpg'),
        'title' => 'All categories',
        'subtitle' => 'The categories an article can belong to',
    ])
@endsection

@section('content')
    <div class="container px-4 px-lg-5">
        <div class="row gx-4 gx-lg-5 justify-content-center">
            <div class="col-md-10 col-lg-8 col-xl-7">
                @forelse($categories as $category)
                    <div class="post-preview">
                        <a href="{{ route('category-detail', [getTranslatedContent($category->slug)]) }}">
                            <h2 class="post-title">@ml($category->name)</h2>
                            <h3 class="post-subtitle">@ml($category->description)</h3>
                        </a>
                        <p class="post-meta">{{ count($category->articles ?? []) }} article(s)</p>
                    </div>
                    <hr class="my-4">
                @empty
                    <p class="text-muted">No categories yet.</p>
                @endforelse
            </div>
        </div>
    </div>
@endsection
