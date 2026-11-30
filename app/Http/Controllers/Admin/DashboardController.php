<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\Desk;
use App\Support\SyncQueue;
use App\User;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function dashboard(): View
    {
        return view('admin.dashboard')->with([
            'articles_counter' => Article::count(),
            'categories_counter' => Category::count(),
            'authors_counter' => Author::count(),
            'desks_counter' => Desk::count(),
            'users_counter' => User::count(),
            'backgroundSync' => (bool) config('laravel-mongo-auto-sync.use_background_sync'),
            'queue' => SyncQueue::status(),
        ]);
    }
}
