@extends('layouts.backend')

@section('title', $desk ? 'Edit desk' : 'New desk')

@section('content')
    <h1 class="h3 mb-4">{{ $desk ? 'Edit desk' : 'New desk' }}</h1>
    @if ($desk)
        <div class="row g-4">
            <div class="col-xl-7"><livewire:admin.desk-form :desk-id="(string) $desk->id" /></div>
            <div class="col-xl-5"><livewire:admin.newsroom-inspector type="desk" :id="(string) $desk->id" /></div>
        </div>
    @else
        <livewire:admin.desk-form />
    @endif
@endsection
