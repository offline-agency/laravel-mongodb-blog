<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Services\ArticleWriter;
use App\Services\CategoryWriter;
use Tests\Concerns\SeedsBlog;
use Tests\TestCase;

/**
 * Both projections, read back from MongoDB after every operation:
 * Article.categories (MiniCategory) and Category.articles (MiniArticle), matched by ref_id.
 */
class SyncLifecycleTest extends TestCase
{
    use SeedsBlog;

    public function test_create_rename_move_and_delete_keep_both_projections_in_sync(): void
    {
        $writer = app(ArticleWriter::class);
        $a = $this->seedCategory('Travel');
        $b = $this->seedCategory('Food');
        $unrelated = $this->seedArticle($a, 'Unrelated article');

        // create in A
        $article = $writer->create($this->articleInput($a, 'Hello Mongo'));
        $id = (string) $article->id;

        $this->assertSame([(string) $a->id], $this->refIds($this->rawDocument('articles', $id), 'categories'));
        $this->assertSame('Hello Mongo', $this->embedded($this->rawDocument('categories', $a->id), 'articles', $id)['title']['en']);
        $this->assertNull($this->embedded($this->rawDocument('categories', $b->id), 'articles', $id));

        // rename (full update, still in A)
        $writer->update(Article::find($id), $this->articleInput($a, 'Hello MongoDB'));

        $categoryA = $this->rawDocument('categories', $a->id);
        $this->assertSame(1, $this->countRefs($categoryA, $id), 'exactly one copy in A');
        $this->assertSame('Hello MongoDB', $this->embedded($categoryA, 'articles', $id)['title']['en']);
        $this->assertSame('hello-mongodb-'.$article->autoincrement_id, $this->embedded($categoryA, 'articles', $id)['slug']['en']);

        // move from A to B
        $writer->update(Article::find($id), $this->articleInput($b, 'Hello MongoDB'));

        $this->assertSame([(string) $b->id], $this->refIds($this->rawDocument('articles', $id), 'categories'));
        $this->assertSame(0, $this->countRefs($this->rawDocument('categories', $a->id), $id), 'no obsolete link in A');
        $categoryB = $this->rawDocument('categories', $b->id);
        $this->assertSame(1, $this->countRefs($categoryB, $id), 'exactly one copy in B');
        $this->assertSame('Hello MongoDB', $this->embedded($categoryB, 'articles', $id)['title']['en']);

        // delete
        $writer->delete(Article::find($id));

        $this->assertNull($this->rawDocument('articles', $id));
        $this->assertSame(0, $this->countRefs($this->rawDocument('categories', $b->id), $id));
        $this->assertSame(0, $this->countRefs($this->rawDocument('categories', $a->id), $id));

        // the unrelated article and its copy in A are untouched
        $unrelatedDocument = $this->rawDocument('articles', $unrelated->id);
        $this->assertSame('Unrelated article', $unrelatedDocument['title']['en']);
        $this->assertSame([(string) $a->id], $this->refIds($unrelatedDocument, 'categories'));
        $this->assertSame(
            [(string) $unrelated->id],
            $this->refIds($this->rawDocument('categories', $a->id), 'articles'),
        );
    }

    public function test_a_partial_rename_updates_the_copy_in_every_category_and_keeps_the_links(): void
    {
        $a = $this->seedCategory('Travel');
        $b = $this->seedCategory('Food');
        $article = $this->seedArticle([$a, $b], 'Hello Mongo');

        app(ArticleWriter::class)->rename($article, 'Renamed in place');

        $this->assertSame([(string) $a->id, (string) $b->id], $this->refIds($this->rawDocument('articles', $article->id), 'categories'));
        foreach ([$a, $b] as $category) {
            $copy = $this->embedded($this->rawDocument('categories', $category->id), 'articles', (string) $article->id);
            $this->assertSame('Renamed in place', $copy['title']['en']);
            $this->assertSame('renamed-in-place-'.$article->autoincrement_id, $copy['slug']['en']);
        }
    }

    public function test_editing_a_category_propagates_its_name_and_image_to_linked_articles(): void
    {
        $category = $this->seedCategory('Travel', 'dog.jpeg');
        $other = $this->seedCategory('Food', 'dog.jpeg');
        $article = $this->seedArticle([$category, $other], 'Hello Mongo');

        app(CategoryWriter::class)->update($category, [
            'name' => 'Journeys',
            'description' => 'Trips and places',
            'media_path' => 'night-sky-2758741.jpg',
        ]);

        $articleDocument = $this->rawDocument('articles', $article->id);
        $mini = $this->embedded($articleDocument, 'categories', (string) $category->id);
        $this->assertSame('Journeys', $mini['name']['en']);
        $this->assertSame('journeys', $mini['slug']['en']);
        $this->assertSame('Trips and places', $mini['description']['en']);
        $this->assertSame('night-sky-2758741.jpg', $mini['img_path']);

        // the other category copy is untouched, and the article is still listed in the category
        $this->assertSame('Food', $this->embedded($articleDocument, 'categories', (string) $other->id)['name']['en']);
        $this->assertSame([(string) $article->id], $this->refIds($this->rawDocument('categories', $category->id), 'articles'));
    }

    public function test_the_embedded_category_image_is_copied_on_creation(): void
    {
        $category = $this->seedCategory('Travel', 'dog.jpeg');
        $article = $this->seedArticle($category);

        $mini = $this->embedded($this->rawDocument('articles', $article->id), 'categories', (string) $category->id);

        $this->assertSame('dog.jpeg', $mini['img_path']);
        $this->assertSame('dog.jpeg', Article::find($article->id)->categories->first()->img_path);
    }

    public function test_article_numbers_are_unique_and_kept_on_update(): void
    {
        $category = $this->seedCategory('Travel');
        $first = $this->seedArticle($category, 'First');
        $second = $this->seedArticle($category, 'Second');

        $this->assertSame($first->autoincrement_id + 1, $second->autoincrement_id);

        $updated = app(ArticleWriter::class)->update($first, $this->articleInput($category, 'First, edited'));

        $this->assertSame($first->autoincrement_id, $updated->autoincrement_id);
        $this->assertSame('first-edited-'.$first->autoincrement_id, getTranslatedContent($updated->slug));
    }

    /**
     * @param  array<string, mixed>|null  $category
     */
    private function countRefs(?array $category, string $articleId): int
    {
        return count(array_filter($this->refIds($category, 'articles'), fn (string $ref) => $ref === $articleId));
    }
}
