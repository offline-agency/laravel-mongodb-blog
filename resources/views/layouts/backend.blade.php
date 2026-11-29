<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="author" content="Offline Agency">
    <title>@yield('title', 'Dashboard') · OA Clean Blog admin</title>
    @vite(['resources/css/admin.scss', 'resources/js/admin.js'])
</head>
<body class="bg-body-tertiary">
<div class="d-flex">
    @include('partial.sidebar')

    <div class="admin-content flex-grow-1">
        <nav class="navbar bg-white shadow-sm px-3 mb-4">
            <button class="btn btn-link d-md-none" type="button" data-bs-toggle="collapse" data-bs-target="#adminSidebar" aria-label="Toggle navigation">
                <i class="fa fa-bars"></i>
            </button>
            <span class="navbar-text ms-auto me-3 small text-secondary">
                {{ auth()->user()->name }} {{ auth()->user()->surname }}
            </span>
            <a class="btn btn-sm btn-outline-secondary" href="{{ route('logout') }}">
                <i class="fas fa-sign-out-alt me-1"></i> Logout
            </a>
        </nav>

        <main class="container-fluid px-4 pb-5">
            @if (session('status'))
                <div class="alert alert-success alert-dismissible fade show" role="status">
                    {{ session('status') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            @endif
            @error('sync')
                <div class="alert alert-danger" role="alert">{{ $message }}</div>
            @enderror

            @yield('content')
        </main>

        <footer class="text-center small text-secondary py-4">
            Copyright &copy; <a href="https://offlineagency.it">Offline Agency</a> {{ date('Y') }}
        </footer>
    </div>
</div>
</body>
</html>
