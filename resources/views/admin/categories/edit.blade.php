@extends('layouts.backend')

@section('title', 'Edit category')

@section('content')
    <h1 class="h3 mb-4">Edit category</h1>
    <livewire:admin.category-form :category-id="(string) $category->id" />
@endsection
