@extends('layouts.backend')

@section('title', 'Categories')

@section('content')
    <div class="d-flex align-items-center mb-4">
        <h1 class="h3 mb-0">Categories</h1>
        <a href="{{ route('admin.category-create') }}" class="btn btn-primary ms-auto"><i class="fas fa-plus me-1"></i> New category</a>
    </div>
    <livewire:admin.category-table />
@endsection
