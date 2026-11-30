<?php

namespace Tests\Feature;

use App\Livewire\Admin\ArticleForm;
use App\Livewire\Admin\AuthorForm;
use App\Livewire\Admin\CategoryForm;
use App\Livewire\Admin\DeskForm;
use App\Livewire\Admin\NewsroomInspector;
use App\Livewire\Admin\SyncHealth;
use App\Livewire\CommentForm;
use App\Models\Author;
use App\Models\Desk;
use App\Services\ArticleWriter;
use App\Services\AuthorWriter;
use App\Services\CategoryWriter;
use App\Services\DeskWriter;
use App\Support\BlogIndexes;
use App\Support\EmbedsOneTargets;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Mockery;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use Tests\Concerns\SeedsBlog;
use Tests\Concerns\SeedsNewsroom;
use Tests\TestCase;

/**
 * Error paths and less travelled branches: what the user sees when AutoSync rejects a write,
 * rate limits, empty inputs, index migrations.
 */
class EdgeCasesTest extends TestCase
{
    use SeedsBlog;
    use SeedsNewsroom;

    private function rejectingWriter(string $class): void
    {
        $writer = Mockery::mock($class);
        $writer->shouldReceive('create', 'update')->andThrow(new InvalidRequestException('Rejected by AutoSync.'));
        $this->app->instance($class, $writer);
    }

    public function test_every_admin_form_shows_a_rejected_write_and_stays_on_the_page(): void
    {
        $this->actingAs($this->seedUser());
        $category = $this->seedCategory('Travel');
        foreach ([ArticleWriter::class, CategoryWriter::class, AuthorWriter::class, DeskWriter::class] as $class) {
            $this->rejectingWriter($class);
        }

        Livewire::test(ArticleForm::class)
            ->set('title', 'Hello')->set('excerpt', 'x')->set('content', 'x')->set('author', 'x')
            ->set('media_path', 'dog.jpeg')->set('publication_date', '2026-03-14T10:00')
            ->set('category_ids', [(string) $category->id])
            ->call('save')->assertHasErrors(['sync'])->assertNoRedirect()->assertSee('Rejected by AutoSync.');
        Livewire::test(CategoryForm::class)
            ->set('name', 'Food')->set('description', 'x')->set('media_path', 'dog.jpeg')
            ->call('save')->assertHasErrors(['sync'])->assertNoRedirect()->assertSee('Rejected by AutoSync.');
        Livewire::test(CategoryForm::class, ['categoryId' => (string) $category->id])
            ->set('name', 'Journeys')
            ->call('save')->assertHasErrors(['sync'])->assertNoRedirect();
        Livewire::test(AuthorForm::class)
            ->set('name', 'Ada Lovelace')
            ->call('save')->assertHasErrors(['sync'])->assertNoRedirect()->assertSee('Rejected by AutoSync.');
        Livewire::test(DeskForm::class)
            ->set('name', 'Travel desk')->set('description', 'x')
            ->call('save')->assertHasErrors(['sync'])->assertNoRedirect()->assertSee('Rejected by AutoSync.');
    }

    public function test_comments_are_rate_limited_per_visitor(): void
    {
        $article = $this->seedArticle($this->seedCategory('Travel'));
        RateLimiter::clear('comment:127.0.0.1');

        for ($i = 0; $i < 5; $i++) {
            Livewire::test(CommentForm::class, ['articleId' => (string) $article->id])
                ->set('author', 'Reader')->set('body', "Comment $i")
                ->call('save')->assertHasNoErrors();
        }

        Livewire::test(CommentForm::class, ['articleId' => (string) $article->id])
            ->set('author', 'Reader')->set('body', 'One too many')
            ->call('save')->assertHasErrors(['body']);
        $this->assertSame(5, $article->comments()->count());
    }

    public function test_the_embedded_website_and_links_are_relations(): void
    {
        $author = app(AuthorWriter::class)->create($this->authorInput(
            'Ada Lovelace',
            website: 'https://ada.example',
            links: [['label' => 'Notes', 'url' => 'https://ada.example/notes']],
        ));

        $author = Author::find($author->id);
        $this->assertSame('https://ada.example', $author->website()->first()?->url ?? $author->website->url);
        $this->assertSame(['Notes'], $author->links()->get()->pluck('label')->all());
    }

    public function test_clearing_copies_of_no_source_changes_nothing(): void
    {
        $ada = $this->seedAuthor('Ada Lovelace');
        $desk = $this->seedDesk('Travel desk', $ada);

        EmbedsOneTargets::clear(Desk::class, 'head', null);

        $this->assertSame((string) $ada->id, $this->embeddedRef($this->rawDocument('desks', $desk->id), 'head'));
    }

    public function test_the_desk_inspector_shows_its_head(): void
    {
        $ada = $this->seedAuthor('Ada Lovelace');
        $desk = $this->seedDesk('Travel desk', $ada);

        Livewire::test(NewsroomInspector::class, ['type' => 'desk', 'id' => (string) $desk->id])
            ->assertSee('Ada Lovelace')->assertSee('.headed_desk')->assertDontSee('stale copy');
    }

    public function test_an_unexpected_analyse_output_has_no_summary(): void
    {
        $this->assertNull(SyncHealth::parseSummary('Something else entirely'));
        $this->assertSame(['anomalies' => 2, 'errors' => 1, 'repairs' => 3], SyncHealth::parseSummary('Analysis finished: 2 anomalies, 1 error, 3 repair jobs dispatched.'));
    }

    public function test_the_index_migrations_create_and_drop_the_indexes(): void
    {
        $database = DB::connection('mongodb')->getDatabase();
        $names = fn (string $collection) => array_map(fn ($index) => $index->getName(), iterator_to_array($database->selectCollection($collection)->listIndexes()));

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $this->assertContains('category_page', $names('articles'));
        $this->assertContains('article_copies', $names('categories'));
        $this->assertContains('head_copies', $names('desks'));
        $this->assertContains('author_unique', $names('author_profiles'));
        $this->assertSame(array_keys(BlogIndexes::definitions()), ['articles', 'categories', 'comments']);

        $this->artisan('migrate:rollback', ['--force' => true])->assertSuccessful();

        $this->assertSame(['_id_'], $names('articles'));
        $this->assertSame(['_id_'], $names('desks'));

        // dropping again is harmless
        BlogIndexes::drop($database);
        $this->assertSame(['_id_'], $names('categories'));
    }
}
