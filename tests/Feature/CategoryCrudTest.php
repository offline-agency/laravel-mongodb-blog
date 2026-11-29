<?php

namespace Tests\Feature;

use App\Models\Category;
use Tests\Concerns\SeedsBlog;
use Tests\TestCase;

/**
 * Authenticated HTML form submissions to CategoryCrudController (review finding 3).
 */
class CategoryCrudTest extends TestCase
{
    use SeedsBlog;

    public function test_an_authenticated_user_creates_a_category(): void
    {
        $this->actingAs($this->seedUser())
            ->post('/admin/categories/store', ['name' => 'Food', 'description' => 'About food', 'media_path' => 'dog.jpeg'])
            ->assertRedirect(route('admin.category-index'));

        $document = $this->rawDocument('categories', Category::firstOrFail()->id);
        $this->assertSame(['en' => 'Food'], $document['name']);
        $this->assertSame(['en' => 'food'], $document['slug']);
        $this->assertSame('dog.jpeg', $document['media_path']);
        $this->assertSame([], $document['articles']);
    }

    public function test_two_categories_cannot_share_a_slug(): void
    {
        $this->seedCategory('Food');

        $this->actingAs($this->seedUser())
            ->post('/admin/categories/store', ['name' => 'food', 'description' => 'Again', 'media_path' => 'dog.jpeg'])
            ->assertSessionHasErrors('name');

        $this->assertSame(1, Category::count());
    }

    public function test_deleting_a_category_removes_it_from_its_articles_only(): void
    {
        $a = $this->seedCategory('Travel');
        $b = $this->seedCategory('Food');
        $article = $this->seedArticle([$a, $b], 'Hello Mongo');
        $other = $this->seedArticle($b, 'Only food');

        $this->actingAs($this->seedUser())
            ->post('/admin/categories/'.$a->id.'/delete')
            ->assertRedirect(route('admin.category-index'));

        $this->assertNull($this->rawDocument('categories', $a->id), 'A is gone');

        $articleDocument = $this->rawDocument('articles', $article->id);
        $this->assertSame([(string) $b->id], $this->refIds($articleDocument, 'categories'), 'only B remains on the article');
        $this->assertSame('Food', $this->embedded($articleDocument, 'categories', (string) $b->id)['name']['en']);
        $this->assertSame(['en' => 'Hello Mongo'], $articleDocument['title']);
        $this->assertSame(['en' => 'Content of Hello Mongo'], $articleDocument['content']);

        $this->assertSame([(string) $article->id, (string) $other->id], $this->refIds($this->rawDocument('categories', $b->id), 'articles'));
        $this->assertSame([(string) $b->id], $this->refIds($this->rawDocument('articles', $other->id), 'categories'));
    }

    public function test_updating_a_category_propagates_name_and_image(): void
    {
        $category = $this->seedCategory('Travel', 'dog.jpeg');
        $article = $this->seedArticle($category);

        $this->actingAs($this->seedUser())
            ->post('/admin/categories/'.$category->id, ['name' => 'Journeys', 'description' => 'Trips', 'media_path' => 'night-sky-2758741.jpg'])
            ->assertRedirect(route('admin.category-index'));

        $mini = $this->embedded($this->rawDocument('articles', $article->id), 'categories', (string) $category->id);
        $this->assertSame('Journeys', $mini['name']['en']);
        $this->assertSame('night-sky-2758741.jpg', $mini['img_path']);
        $this->assertSame([(string) $article->id], $this->refIds($this->rawDocument('categories', $category->id), 'articles'));
    }

    public function test_invalid_input_and_missing_categories(): void
    {
        $this->actingAs($this->seedUser());

        $this->post('/admin/categories/store', ['name' => '', 'description' => 'x', 'media_path' => 'dog.jpeg'])->assertSessionHasErrors('name');
        $this->post('/admin/categories/store', ['name' => 'X', 'description' => 'x', 'media_path' => 'nope.png'])->assertSessionHasErrors('media_path');
        $this->post('/admin/categories/aaaaaaaaaaaaaaaaaaaaaaaa', ['name' => 'X', 'description' => 'x', 'media_path' => 'dog.jpeg'])->assertNotFound();
        $this->post('/admin/categories/aaaaaaaaaaaaaaaaaaaaaaaa/delete')->assertNotFound();

        $this->assertSame(0, Category::count());
    }
}
