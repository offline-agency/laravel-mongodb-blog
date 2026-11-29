<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use Tests\Concerns\SeedsBlog;
use Tests\TestCase;

/**
 * Authenticated HTML form submissions to ArticleCrudController (review finding 2).
 */
class ArticleCrudTest extends TestCase
{
    use SeedsBlog;

    /**
     * @return array<string, mixed>
     */
    private function form(Category ...$categories): array
    {
        return [
            'title' => 'Hello Mongo',
            'excerpt' => 'A short summary',
            'content' => 'The body of the article',
            'author' => 'Jane Doe',
            'media_path' => 'dog.jpeg',
            'publication_date' => '2026-03-14T10:00',
            'category_ids' => array_map(fn (Category $category) => (string) $category->id, $categories),
        ];
    }

    public function test_an_authenticated_user_creates_an_article_with_its_categories(): void
    {
        $travel = $this->seedCategory('Travel');
        $food = $this->seedCategory('Food');

        $this->actingAs($this->seedUser())
            ->post('/admin/articles/store', $this->form($travel, $food))
            ->assertRedirect(route('admin.article-index'))
            ->assertSessionHas('status');

        $article = Article::firstOrFail();
        $document = $this->rawDocument('articles', $article->id);

        $this->assertSame(['en' => 'Hello Mongo'], $document['title']);
        $this->assertSame(['en' => 'A short summary'], $document['excerpt']);
        $this->assertSame(['en' => 'The body of the article'], $document['content']);
        $this->assertSame(['en' => 'hello-mongo-1'], $document['slug']);
        $this->assertSame(1, $document['autoincrement_id']);
        $this->assertSame('2026-03-14 10:00:00', $article->publication_date->toDateTimeString());
        $this->assertSame([(string) $travel->id, (string) $food->id], $this->refIds($document, 'categories'));
        $this->assertSame('Travel', $this->embedded($document, 'categories', (string) $travel->id)['name']['en']);
        $this->assertSame('dog.jpeg', $this->embedded($document, 'categories', (string) $travel->id)['img_path']);
        $this->assertSame([(string) $article->id], $this->refIds($this->rawDocument('categories', $travel->id), 'articles'));
        $this->assertSame([(string) $article->id], $this->refIds($this->rawDocument('categories', $food->id), 'articles'));
    }

    public function test_the_category_payload_is_built_on_the_server(): void
    {
        $travel = $this->seedCategory('Travel');

        // a forged embedded payload in the request is ignored: only category_ids are read
        $this->actingAs($this->seedUser())
            ->post('/admin/articles/store', $this->form($travel) + [
                'categories' => json_encode([['ref_id' => (string) $travel->id, 'name' => 'Forged', 'slug' => 'forged', 'description' => '', 'img_path' => 'evil.png']]),
                'autoincrement_id' => 999,
            ])
            ->assertRedirect(route('admin.article-index'));

        $document = $this->rawDocument('articles', Article::firstOrFail()->id);
        $this->assertSame('Travel', $this->embedded($document, 'categories', (string) $travel->id)['name']['en']);
        $this->assertSame('dog.jpeg', $this->embedded($document, 'categories', (string) $travel->id)['img_path']);
        $this->assertSame(1, $document['autoincrement_id']);
    }

    public function test_editing_keeps_the_number_and_moves_the_article(): void
    {
        $travel = $this->seedCategory('Travel');
        $food = $this->seedCategory('Food');
        $article = $this->seedArticle($travel, 'Hello Mongo');

        $this->actingAs($this->seedUser())
            ->post('/admin/articles/'.$article->id, ['title' => 'Hello MongoDB'] + $this->form($food))
            ->assertRedirect(route('admin.article-index'));

        $document = $this->rawDocument('articles', $article->id);
        $this->assertSame($article->autoincrement_id, $document['autoincrement_id']);
        $this->assertSame(['en' => 'hello-mongodb-'.$article->autoincrement_id], $document['slug']);
        $this->assertSame([(string) $food->id], $this->refIds($document, 'categories'));
        $this->assertSame([], $this->refIds($this->rawDocument('categories', $travel->id), 'articles'));
        $this->assertSame('Hello MongoDB', $this->embedded($this->rawDocument('categories', $food->id), 'articles', (string) $article->id)['title']['en']);
    }

    public function test_deleting_removes_the_article_and_its_copies(): void
    {
        $travel = $this->seedCategory('Travel');
        $article = $this->seedArticle($travel, 'Hello Mongo');
        $kept = $this->seedArticle($travel, 'Still here');

        $this->actingAs($this->seedUser())
            ->post('/admin/articles/'.$article->id.'/delete')
            ->assertRedirect(route('admin.article-index'));

        $this->assertNull($this->rawDocument('articles', $article->id));
        $this->assertSame([(string) $kept->id], $this->refIds($this->rawDocument('categories', $travel->id), 'articles'));
    }

    public function test_invalid_input_is_rejected_before_anything_is_written(): void
    {
        $travel = $this->seedCategory('Travel');
        $this->actingAs($this->seedUser());

        $this->from('/admin/articles/create')
            ->post('/admin/articles/store', ['title' => ''] + $this->form($travel))
            ->assertRedirect('/admin/articles/create')
            ->assertSessionHasErrors('title');

        $this->post('/admin/articles/store', ['category_ids' => []] + $this->form())
            ->assertSessionHasErrors('category_ids');

        $this->post('/admin/articles/store', ['media_path' => '../../.env'] + $this->form($travel))
            ->assertSessionHasErrors('media_path');

        $this->post('/admin/articles/store', ['category_ids' => ['aaaaaaaaaaaaaaaaaaaaaaaa']] + $this->form())
            ->assertSessionHasErrors('category_ids');

        $this->post('/admin/articles/store', ['category_ids' => [['$ne' => null]]] + $this->form())
            ->assertSessionHasErrors('category_ids.0');

        $this->assertSame(0, Article::count());
        $this->assertSame([], $this->refIds($this->rawDocument('categories', $travel->id), 'articles'));
    }

    public function test_missing_articles_return_404(): void
    {
        $this->actingAs($this->seedUser());
        $travel = $this->seedCategory('Travel');

        $this->post('/admin/articles/aaaaaaaaaaaaaaaaaaaaaaaa', $this->form($travel))->assertNotFound();
        $this->post('/admin/articles/aaaaaaaaaaaaaaaaaaaaaaaa/delete')->assertNotFound();
    }
}
