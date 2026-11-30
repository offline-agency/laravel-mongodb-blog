@extends('layouts.backend')

@section('title', $author ? 'Edit author' : 'New author')

@section('content')
    <h1 class="h3 mb-4">{{ $author ? 'Edit author' : 'New author' }}</h1>
    @if ($author)
        <div class="row g-4">
            <div class="col-xl-7"><livewire:admin.author-form :author-id="(string) $author->id" /></div>
            <div class="col-xl-5"><livewire:admin.newsroom-inspector type="author" :id="(string) $author->id" /></div>
        </div>
    @else
        <livewire:admin.author-form />
    @endif
@endsection
