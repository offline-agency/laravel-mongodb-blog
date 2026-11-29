@extends('layouts.backend')

@section('title', 'Edit article')

@section('content')
    <h1 class="h3 mb-4">Edit article <span class="text-secondary">#{{ $article->autoincrement_id }}</span></h1>
    <div class="row g-4">
        <div class="col-xxl-7">
            <livewire:admin.article-form :article-id="(string) $article->id" />
        </div>
        <div class="col-xxl-5">
            <livewire:admin.projection-inspector :article-id="(string) $article->id" />
        </div>
    </div>
@endsection
