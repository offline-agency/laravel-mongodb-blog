<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Category;
use App\User;

class DashboardController extends Controller
{
    public function dashboard()
    {
        $categories_counter = Category::count();
        $articles_counter = Article::count();
        $users_counter = User::count();

        return view('admin.dashboard')->with([
            'articles_counter' => $articles_counter,
            'categories_counter' => $categories_counter,
            'users_counter' => $users_counter
        ]);
    }
}
