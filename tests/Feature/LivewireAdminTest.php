<?php

namespace Tests\Feature;

use App\Livewire\Admin\ArticleForm;
use App\Livewire\Admin\ArticleTable;
use App\Livewire\Admin\CategoryForm;
use App\Livewire\Admin\CategoryTable;
use App\Livewire\Admin\ProjectionInspector;
use App\Livewire\CommentForm;
use App\Models\Article;
use App\Models\Category;
use App\Models\Comment;
use Livewire\Livewire;
use Tests\Concerns\SeedsBlog;
use Tests\TestCase;

/**
 * The README walkthrough, driven through the Livewire admin screens after the seeded login.
 */
class LivewireAdminTest extends TestCase
{
    use SeedsBlog;

    public function test_walkthrough_create_rename_move_and_delete_from_the_admin(): void
    {
        // the seeded login
        $this->seedUser();
        $this->post('/login', ['email' => 'test@test.com', 'password' => 'demo'])->assertRedirect('/admin/dashboard');

        // two categories, created from the admin form
        foreach (['Travel', 'Food'] as $name) {
            Livewire::test(CategoryForm::class)
                ->set('name', $name)
                ->set('description', 'About '.$name)
                ->set('media_path', 'dog.jpeg')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(route('admin.category-index'));
        }
        $a = Category::where('slug.en', 'travel')->firstOrFail();
        $b = Category::where('slug.en', 'food')->firstOrFail();

        // create in A
        Livewire::test(ArticleForm::class)
            ->set('title', 'Hello Mongo')
            ->set('excerpt', 'Summary')
            ->set('content', 'Body')
            ->set('author', 'Jane Doe')
            ->set('media_path', 'dog.jpeg')
            ->set('publication_date', '2026-03-14T10:00')
            ->set('category_ids', [(string) $a->id])
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('admin.article-index'));
        $article = Article::firstOrFail();
        $id = (string) $article->id;
        $this->assertSame([$id], $this->refIds($this->rawDocument('categories', $a->id), 'articles'));

        // rename from the list (partial request)
        Livewire::test(ArticleTable::class)
            ->call('startRename', $id)
            ->assertSet('newTitle', 'Hello Mongo')
            ->set('newTitle', 'Hello MongoDB')
            ->call('saveRename')
            ->assertHasNoErrors()
            ->assertSee('Hello MongoDB');
        $this->assertSame('Hello MongoDB', $this->embedded($this->rawDocument('categories', $a->id), 'articles', $id)['title']['en']);

        // move from A to B in the edit form, which loads the stored values
        Livewire::test(ArticleForm::class, ['articleId' => $id])
            ->assertSet('title', 'Hello MongoDB')
            ->assertSet('category_ids', [(string) $a->id])
            ->set('category_ids', [(string) $b->id])
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame([(string) $b->id], $this->refIds($this->rawDocument('articles', $id), 'categories'));
        $this->assertSame([], $this->refIds($this->rawDocument('categories', $a->id), 'articles'));
        $this->assertSame([$id], $this->refIds($this->rawDocument('categories', $b->id), 'articles'));

        // the public category pages follow
        $this->get('/category/food')->assertOk()->assertSee('Hello MongoDB');
        $this->get('/category/travel')->assertOk()->assertDontSee('Hello MongoDB');

        // delete from the list
        Livewire::test(ArticleTable::class)->call('delete', $id)->assertDontSee('Hello MongoDB');
        $this->assertNull($this->rawDocument('articles', $id));
        $this->assertSame([], $this->refIds($this->rawDocument('categories', $b->id), 'articles'));
    }

    public function test_the_article_form_shows_validation_errors(): void
    {
        $this->actingAs($this->seedUser());

        Livewire::test(ArticleForm::class)
            ->set('title', '')
            ->set('category_ids', [])
            ->call('save')
            ->assertHasErrors(['title' => 'required', 'category_ids' => 'required', 'excerpt' => 'required']);

        $this->assertSame(0, Article::count());
    }

    public function test_the_projection_inspector_shows_both_copies(): void
    {
        $this->actingAs($this->seedUser());
        $category = $this->seedCategory('Travel');
        $article = $this->seedArticle($category, 'Hello Mongo');

        Livewire::test(ProjectionInspector::class, ['articleId' => (string) $article->id])
            ->assertSee((string) $category->id)
            ->assertSee('linked')
            ->assertDontSee('stale copy')
            ->assertDontSee('missing copy');
    }

    public function test_deleting_a_category_from_the_list(): void
    {
        $this->actingAs($this->seedUser());
        $a = $this->seedCategory('Travel');
        $b = $this->seedCategory('Food');
        $article = $this->seedArticle([$a, $b]);

        Livewire::test(CategoryTable::class)
            ->call('delete', (string) $a->id)
            ->assertDontSee('Travel')
            ->assertSee('Food');

        $this->assertSame([(string) $b->id], $this->refIds($this->rawDocument('articles', $article->id), 'categories'));
    }

    public function test_readers_comment_through_the_has_many_relationship(): void
    {
        $category = $this->seedCategory('Travel');
        $article = $this->seedArticle($category, 'Hello Mongo');

        Livewire::test(CommentForm::class, ['articleId' => (string) $article->id])
            ->set('author', 'Ada')
            ->set('body', 'Great post')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Great post')
            ->assertSet('body', '');

        Livewire::test(CommentForm::class, ['articleId' => (string) $article->id])
            ->set('author', 'Linus')
            ->set('body', '<script>alert(1)</script>')
            ->call('save')
            ->assertSee('&lt;script&gt;', false);

        $this->assertSame(['Ada', 'Linus'], Comment::where('article_id', (string) $article->id)->orderBy('created_at')->pluck('author')->all());

        // a full update of the article keeps the comments, deleting the article deletes them
        app(\App\Services\ArticleWriter::class)->update($article, $this->articleInput($category, 'Hello again'));
        $this->assertSame(2, Comment::where('article_id', (string) $article->id)->count());

        $this->get('/'.getTranslatedContent(Article::find($article->id)->slug))->assertOk()->assertSee('Comments (2)')->assertSee('Great post');

        app(\App\Services\ArticleWriter::class)->delete($article);
        $this->assertSame(0, Comment::count());
    }

    public function test_comment_validation(): void
    {
        $article = $this->seedArticle($this->seedCategory('Travel'));

        Livewire::test(CommentForm::class, ['articleId' => (string) $article->id])
            ->set('author', '')
            ->set('body', str_repeat('x', 1001))
            ->call('save')
            ->assertHasErrors(['author' => 'required', 'body' => 'max']);

        $this->assertSame(0, Comment::count());
    }
}
