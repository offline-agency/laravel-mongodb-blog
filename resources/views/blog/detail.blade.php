@extends('layouts.blog')

@section('title', getTranslatedContent($article->title))

@section('header')
    <header class="masthead" style="background-image: url('{{ asset('images/blog/'.$article->media_path) }}')">
        <div class="container position-relative px-4 px-lg-5">
            <div class="row gx-4 gx-lg-5 justify-content-center">
                <div class="col-md-10 col-lg-8 col-xl-7">
                    <div class="post-heading">
                        <h1>@ml($article->title)</h1>
                        <h2 class="subheading">@ml($article->excerpt)</h2>
                        <span class="meta">Posted by {{ $article->author }} on {{ formatDate($article->publication_date) }}</span>
                        <p class="mt-3">
                            @foreach($article->categories as $category)
                                <a href="{{ route('category-detail', [getTranslatedContent($category->slug)]) }}" class="badge text-bg-info category-badge">@ml($category->name)</a>
                            @endforeach
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </header>
@endsection

@section('content')
    <article class="mb-4">
        <div class="container px-4 px-lg-5">
            <div class="row gx-4 gx-lg-5 justify-content-center">
                <div class="col-md-10 col-lg-8 col-xl-7">
                    <p>@ml($article->content)</p>
                    <hr class="my-5">
                    <livewire:comment-form :article-id="(string) $article->id" />
                </div>
            </div>
        </div>
    </article>
@endsection
