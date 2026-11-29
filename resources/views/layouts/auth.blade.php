<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="author" content="Offline Agency">
    <title>Login · OA Clean Blog admin</title>
    @vite(['resources/css/admin.scss', 'resources/js/admin.js'])
</head>
<body class="bg-primary-subtle">
<div class="container">
    @yield('content')
</div>
</body>
</html>
