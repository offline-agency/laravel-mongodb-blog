@php($link = fn (string $pattern) => request()->routeIs($pattern) ? 'nav-link active' : 'nav-link')
<aside id="adminSidebar" class="admin-sidebar collapse d-md-block flex-shrink-0 p-3">
    <a class="d-block text-white text-decoration-none fw-bold mb-4" href="{{ route('blog') }}">
        <i class="fas fa-feather-pointed me-2"></i> OA Clean Blog
    </a>
    <ul class="nav nav-pills flex-column gap-1">
        <li class="nav-item">
            <a class="{{ $link('admin.dashboard') }}" href="{{ route('admin.dashboard') }}"><i class="fas fa-fw fa-gauge me-2"></i> Dashboard</a>
        </li>
        <li class="sidebar-heading mt-3 mb-1 px-3">Blog</li>
        <li class="nav-item">
            <a class="{{ $link('admin.article-*') }}" href="{{ route('admin.article-index') }}"><i class="far fa-fw fa-newspaper me-2"></i> Articles</a>
        </li>
        <li class="nav-item">
            <a class="nav-link" href="{{ route('admin.article-create') }}"><i class="fas fa-fw fa-plus me-2"></i> New article</a>
        </li>
        <li class="nav-item">
            <a class="{{ $link('admin.category-*') }}" href="{{ route('admin.category-index') }}"><i class="fas fa-fw fa-tag me-2"></i> Categories</a>
        </li>
        <li class="nav-item">
            <a class="nav-link" href="{{ route('admin.category-create') }}"><i class="fas fa-fw fa-plus me-2"></i> New category</a>
        </li>
        <li class="sidebar-heading mt-3 mb-1 px-3">Newsroom</li>
        <li class="nav-item">
            <a class="{{ $link('admin.author-*') }}" href="{{ route('admin.author-index') }}"><i class="fas fa-fw fa-user-pen me-2"></i> Authors</a>
        </li>
        <li class="nav-item">
            <a class="{{ $link('admin.desk-*') }}" href="{{ route('admin.desk-index') }}"><i class="fas fa-fw fa-people-group me-2"></i> Desks</a>
        </li>
        <li class="sidebar-heading mt-3 mb-1 px-3">AutoSync</li>
        <li class="nav-item">
            <a class="{{ $link('admin.sync') }}" href="{{ route('admin.sync') }}"><i class="fas fa-fw fa-stethoscope me-2"></i> Sync health</a>
        </li>
        <li class="nav-item">
            <a class="{{ $link('admin.docs') }}" href="{{ route('admin.docs') }}"><i class="fas fa-fw fa-book me-2"></i> Docs</a>
        </li>
    </ul>
</aside>
