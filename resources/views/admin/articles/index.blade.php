@extends('layouts.backend')

@section('title', 'Articles')

@section('content')
    <div class="d-flex align-items-center mb-4">
        <h1 class="h3 mb-0">Articles</h1>
        <a href="{{ route('admin.article-create') }}" class="btn btn-primary ms-auto"><i class="fas fa-plus me-1"></i> New article</a>
    </div>
    <livewire:admin.article-table />
@endsection
