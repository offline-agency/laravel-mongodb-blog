@extends('layouts.backend')

@section('title', 'Desks')

@section('content')
    <div class="d-flex align-items-center mb-4">
        <h1 class="h3 mb-0">Desks</h1>
        <a href="{{ route('admin.desk-create') }}" class="btn btn-primary ms-auto"><i class="fas fa-plus me-1"></i> New desk</a>
    </div>
    <livewire:admin.desk-table />
@endsection
