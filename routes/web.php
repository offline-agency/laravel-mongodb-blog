<?php

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

use App\Http\Controllers\Admin\ArticleCrudController;
use App\Http\Controllers\Admin\CategoryCrudController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DocsController;
use App\Http\Controllers\Admin\NewsroomController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\HomeController;
use Illuminate\Support\Facades\Route;

// Authentication Routes...
Route::get('login', [LoginController::class, 'showLoginForm'])->name('login');
Route::post('login', [LoginController::class, 'login']);
Route::get('logout', [LoginController::class, 'logout'])->name('logout');

Route::get('/', [HomeController::class, 'blog'])->name('blog');

Route::get('/category', [HomeController::class, 'categoryList'])->name('category-list');

Route::get('/category/{slug}', [HomeController::class, 'categoryDetail'])->name('category-detail');

Route::get('/newsroom', [HomeController::class, 'newsroom'])->name('newsroom');

Route::get('/authors', [HomeController::class, 'authorList'])->name('author-list');

Route::get('/authors/{slug}', [HomeController::class, 'authorDetail'])->name('author-detail');

Route::group(['prefix' => 'admin', 'as' => 'admin.', 'middleware' => 'auth'], function () {

    // Dashboard (/admin lands here)
    Route::redirect('/', '/admin/dashboard');
    Route::get('/dashboard', [DashboardController::class, 'dashboard'])->name('dashboard');

    // Articles
    Route::get('/articles', [ArticleCrudController::class, 'index'])->name('article-index');
    Route::get('/articles/create', [ArticleCrudController::class, 'create'])->name('article-create');
    Route::post('/articles/store', [ArticleCrudController::class, 'store'])->name('article-store');
    Route::get('/articles/{id}/edit', [ArticleCrudController::class, 'edit'])->name('article-edit');
    Route::post('/articles/{id}', [ArticleCrudController::class, 'update'])->name('article-update');
    Route::post('/articles/{id}/delete', [ArticleCrudController::class, 'destroy'])->name('article-destroy');

    // Categories
    Route::get('/categories', [CategoryCrudController::class, 'index'])->name('category-index');
    Route::get('/categories/create', [CategoryCrudController::class, 'create'])->name('category-create');
    Route::post('/categories/store', [CategoryCrudController::class, 'store'])->name('category-store');
    Route::get('/categories/{id}/edit', [CategoryCrudController::class, 'edit'])->name('category-edit');
    Route::post('/categories/{id}', [CategoryCrudController::class, 'update'])->name('category-update');
    Route::post('/categories/{id}/delete', [CategoryCrudController::class, 'destroy'])->name('category-destroy');

    // Newsroom: the relationship types that articles and categories do not use
    Route::get('/authors', [NewsroomController::class, 'authors'])->name('author-index');
    Route::get('/authors/create', [NewsroomController::class, 'createAuthor'])->name('author-create');
    Route::get('/authors/{id}/edit', [NewsroomController::class, 'editAuthor'])->name('author-edit');
    Route::get('/desks', [NewsroomController::class, 'desks'])->name('desk-index');
    Route::get('/desks/create', [NewsroomController::class, 'createDesk'])->name('desk-create');
    Route::get('/desks/{id}/edit', [NewsroomController::class, 'editDesk'])->name('desk-edit');

    // Docs: the repository's Markdown documentation
    Route::get('/docs/{page?}', [DocsController::class, 'show'])->name('docs');

    // Sync health: mongo-sync:check-config, mongo-sync:analyse [--fix], mongo-sync:sync-collection
    Route::view('/sync', 'admin.sync')->name('sync');

    // Compatibility with the category URLs of the 1.x demo (/admin/admin/categories...).
    // GET requests are moved permanently; POST requests keep their method and body (308).
    Route::permanentRedirect('/admin/categories', '/admin/categories');
    Route::permanentRedirect('/admin/categories/create', '/admin/categories/create');
    Route::redirect('/admin/categories/store', '/admin/categories/store', 308);
    Route::redirect('/admin/categories/{id}/delete', '/admin/categories/{id}/delete', 308);
});

// Article detail: a single-segment catch-all, declared last so it never shadows another page.
Route::get('/{slug}', [HomeController::class, 'articleDetail'])->name('article-detail');
