@extends('layouts.backend')

@section('title', 'Authors')

@section('content')
    <div class="d-flex align-items-center mb-4">
        <h1 class="h3 mb-0">Authors</h1>
        <a href="{{ route('admin.author-create') }}" class="btn btn-primary ms-auto"><i class="fas fa-plus me-1"></i> New author</a>
    </div>
    <livewire:admin.author-table />
@endsection
