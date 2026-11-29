<div class="post-preview">
    <a href="{{ route('article-detail', [getTranslatedContent($article->slug)]) }}">
        <h2 class="post-title">@ml($article->title)</h2>
        <h3 class="post-subtitle">@ml($article->excerpt)</h3>
    </a>
    <p class="post-meta">
        Posted by <span class="text-info">{{ $article->author }}</span>
        on <span class="text-info">{{ formatDate($article->publication_date) }}</span>
    </p>
    <p>
        @foreach($article->categories as $category)
            <a href="{{ route('category-detail', [getTranslatedContent($category->slug)]) }}" class="badge text-bg-info category-badge">@ml($category->name)</a>
        @endforeach
    </p>
</div>
<hr class="my-4">
