<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\Desk;

class HomeController extends Controller
{
    public function blog()
    {
        $articles = Article::orderBy('publication_date', 'desc')
            ->orderBy('autoincrement_id', 'desc')
            ->simplePaginate(10);

        return view('blog.index')->with([
            'articles' => $articles,
        ]);
    }

    public function articleDetail($slug)
    {
        $article = Article::where('slug.'.cl(), $slug)->first();

        abort_if(is_null($article), 404);

        return view('blog.detail')->with([
            'article' => $article,
        ]);
    }

    public function categoryList()
    {
        $categories = Category::orderBy('name.'.cl())->get();

        return view('category.list')->with([
            'categories' => $categories,
        ]);
    }

    /**
     * The category page reads the articles collection: it matches the MiniCategory copies
     * embedded in Article.categories, so one indexed query returns the page with the
     * categories of every article. Category.articles is the reverse copy, kept for screens
     * that start from the category (the admin list, a sidebar, a feed).
     */
    public function categoryDetail($slug)
    {
        $category = Category::where('slug.'.cl(), $slug)->first();

        abort_if(is_null($category), 404);

        $articles = Article::where('categories.slug.'.cl(), $slug)
            ->orderBy('publication_date', 'desc')
            ->orderBy('autoincrement_id', 'desc')
            ->simplePaginate(10);

        return view('category.detail')->with([
            'category' => $category,
            'articles' => $articles,
        ]);
    }

    /**
     * One query on the desks collection: each desk embeds a copy of its head and of its authors.
     */
    public function newsroom()
    {
        return view('newsroom.index')->with([
            'desks' => Desk::orderBy('name')->get(),
        ]);
    }

    /**
     * One query: each author embeds a copy of its desk.
     */
    public function authorList()
    {
        return view('author.list')->with([
            'authors' => Author::orderBy('name')->get(),
        ]);
    }

    /**
     * Two queries: the author, which embeds its desk, the desk it heads, its website and its links,
     * then its profile, a separate document (HasOne).
     */
    public function authorDetail($slug)
    {
        $author = Author::where('slug', $slug)->first();

        abort_if(is_null($author), 404);

        return view('author.detail')->with([
            'author' => $author,
            'stored' => $author->getAttributes(),
            'profile' => $author->profile()->first(),
        ]);
    }
}
