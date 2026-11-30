<?php

namespace Tests\Feature;

use App\Livewire\Admin\ArticleForm;
use App\Livewire\Admin\SyncHealth;
use App\Models\Article;
use App\Models\Category;
use App\Services\ArticleWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use Tests\Concerns\SeedsBlog;
use Tests\TestCase;

/**
 * The laravel-mongo-auto-sync 4.0 features shown by the demo.
 */
class AutoSyncFeaturesTest extends TestCase
{
    use SeedsBlog;

    public function test_a_full_request_without_a_relationship_is_rejected_before_writing(): void
    {
        $category = $this->seedCategory('Travel');

        try {
            (new Article)->storeWithSync(new Request, [
                'title' => 'Incomplete', 'excerpt' => 'x', 'content' => 'x', 'author' => 'x', 'media_path' => 'dog.jpeg',
                'publication_date' => '2026-03-14 10:00:00', 'slug' => 'incomplete-1', 'autoincrement_id' => 1,
                'categories' => json_encode([['ref_id' => (string) $category->id, 'name' => 'Travel', 'slug' => 'travel', 'description' => '', 'img_path' => null]]),
                // 'comments' is missing
            ]);
            $this->fail('InvalidRequestException expected');
        } catch (InvalidRequestException $exception) {
            $this->assertSame("Missing relationship 'comments' in the request.", $exception->getMessage());
        }

        $this->assertSame(0, Article::count());
        $this->assertSame([], $this->refIds($this->rawDocument('categories', $category->id), 'articles'));
    }

    public function test_an_unsafe_ref_id_is_rejected_before_writing(): void
    {
        $category = $this->seedCategory('Travel');
        $article = $this->seedArticle($category);

        $this->expectException(InvalidRequestException::class);

        try {
            $article->updateWithSync(new Request, [
                'categories' => json_encode([['ref_id' => ['$ne' => null], 'name' => 'x', 'slug' => 'x', 'description' => 'x', 'img_path' => null]]),
            ], ['request_type' => 'partial']);
        } finally {
            $this->assertSame([(string) $category->id], $this->refIds($this->rawDocument('articles', $article->id), 'categories'));
        }
    }

    public function test_skipping_target_sync_creates_drift_that_analyse_reports_and_fix_repairs(): void
    {
        $this->actingAs($this->seedUser());
        $category = $this->seedCategory('Travel');

        // a clean database first
        Livewire::test(SyncHealth::class)->call('run', 'analyse')->assertSet('exitCode', 0);

        // 'sync_targets' => false from the admin form: the category does not get its copy
        Livewire::test(ArticleForm::class)
            ->set('title', 'Unsynced')->set('excerpt', 'x')->set('content', 'x')->set('author', 'x')
            ->set('media_path', 'dog.jpeg')->set('publication_date', '2026-03-14T10:00')
            ->set('category_ids', [(string) $category->id])
            ->set('skipTargetSync', true)
            ->call('save')
            ->assertHasNoErrors();
        $article = Article::firstOrFail();
        $this->assertSame([(string) $category->id], $this->refIds($this->rawDocument('articles', $article->id), 'categories'));
        $this->assertSame([], $this->refIds($this->rawDocument('categories', $category->id), 'articles'));

        Livewire::test(SyncHealth::class)
            ->call('run', 'analyse')
            ->assertSet('exitCode', 1)
            ->assertSet('ran', 'mongo-sync:analyse');

        // --fix dispatches a SyncTargetJob (the sync queue runs it at once in the tests)
        Livewire::test(SyncHealth::class)->call('run', 'fix')->assertSet('ran', 'mongo-sync:analyse --fix');
        $this->assertSame([(string) $article->id], $this->refIds($this->rawDocument('categories', $category->id), 'articles'));

        Livewire::test(SyncHealth::class)->call('run', 'analyse')->assertSet('exitCode', 0);
    }

    public function test_check_config_accepts_the_blog_models(): void
    {
        $this->actingAs($this->seedUser());

        Livewire::test(SyncHealth::class)
            ->call('run', 'check-config')
            ->assertSet('exitCode', 0)
            ->assertSee('Check completed.');

        $this->artisan('mongo-sync:check-config')->assertSuccessful();
    }

    public function test_sync_health_analyses_on_load_and_maps_every_relationship(): void
    {
        $this->actingAs($this->seedUser());
        $this->seedArticle($this->seedCategory('Travel'));

        Livewire::test(SyncHealth::class)
            ->assertSet('ran', 'mongo-sync:analyse')
            ->assertSet('exitCode', 0)
            ->assertSet('summary', ['anomalies' => 0, 'errors' => 0, 'repairs' => 0])
            ->assertSee('Every copy matches its source')
            // the relationship map: synced, embedded without target and referenced
            ->assertSeeInOrder(['Article', 'categories', 'Category.articles', 'comments', 'comments collection'])
            ->assertSeeInOrder(['Author', 'desk', 'Desk.authors', 'headed_desk', 'Desk.head', 'website', 'links', 'profile', 'author_profiles collection']);
    }

    public function test_sync_health_reports_anomalies_and_re_syncs_every_model_with_targets(): void
    {
        $this->actingAs($this->seedUser());
        $category = $this->seedCategory('Travel');
        app(ArticleWriter::class)->create($this->articleInput($category), syncTargets: false);

        Livewire::test(SyncHealth::class)
            ->assertSet('exitCode', 1)
            ->assertSet('summary.anomalies', 1)
            ->assertSee('1 copy is out of step')
            ->call('run', 'sync-authors')->assertSet('ran', 'mongo-sync:sync-collection "App\\Models\\Author"')->assertSet('exitCode', 0)
            ->call('run', 'sync-desks')->assertSet('exitCode', 0)
            ->call('run', 'sync-articles')->assertSet('exitCode', 0)
            ->call('run', 'analyse')->assertSet('summary.anomalies', 0);
    }

    public function test_sync_health_shows_the_background_queue_until_the_worker_drains_it(): void
    {
        $this->actingAs($this->seedUser());
        $category = $this->seedCategory('Travel');
        $article = $this->seedArticle($category, 'Hello Mongo');
        config([
            'laravel-mongo-auto-sync.use_background_sync' => true,
            'laravel-mongo-auto-sync.queue_connection' => 'mongodb',
        ]);

        app(ArticleWriter::class)->rename($article, 'Queued title');

        Livewire::test(SyncHealth::class)
            ->assertViewHas('queue', fn (array $queue) => $queue['pending'] === 1 && $queue['reserved'] === 0 && $queue['failed'] === 0)
            ->assertSee('1 sync job waiting')
            ->assertSeeHtml('wire:poll.2s');

        // the page's own button runs the worker until the queue is empty
        Livewire::test(SyncHealth::class)
            ->call('run', 'work')
            ->assertSet('ran', 'queue:work mongodb --stop-when-empty --max-time="30"')
            ->assertSet('exitCode', 0);

        $this->assertSame('Queued title', $this->embedded($this->rawDocument('categories', $category->id), 'articles', (string) $article->id)['title']['en']);
        Livewire::test(SyncHealth::class)
            ->assertViewHas('queue', fn (array $queue) => $queue['pending'] === 0)
            ->assertSee('Queue is empty')
            ->assertDontSeeHtml('wire:poll.2s');
    }

    public function test_re_sync_and_repair_queue_jobs_on_the_sync_queue_even_in_synchronous_mode(): void
    {
        $this->actingAs($this->seedUser());
        $category = $this->seedCategory('Travel');
        $article = app(ArticleWriter::class)->create($this->articleInput($category), syncTargets: false);
        config(['laravel-mongo-auto-sync.queue_connection' => 'mongodb']); // as in .env.example; background sync stays off

        Livewire::test(SyncHealth::class)
            ->call('run', 'fix')
            ->assertSet('summary.repairs', 1)
            ->assertSee('1 repair job queued')
            ->assertViewHas('queue', fn (array $queue) => $queue['pending'] === 1);
        $this->assertSame([], $this->refIds($this->rawDocument('categories', $category->id), 'articles'), 'nothing written until a worker runs');

        Livewire::test(SyncHealth::class)
            ->call('run', 'work')
            ->call('run', 'analyse')
            ->assertSet('summary.anomalies', 0)
            ->assertViewHas('queue', fn (array $queue) => $queue['pending'] === 0);
        $this->assertSame([(string) $article->id], $this->refIds($this->rawDocument('categories', $category->id), 'articles'));
    }

    public function test_sync_health_only_runs_its_own_commands(): void
    {
        $this->actingAs($this->seedUser());

        Livewire::test(SyncHealth::class)->call('run', 'migrate:fresh')->assertNotFound();
    }

    public function test_background_sync_queues_the_target_writes(): void
    {
        $category = $this->seedCategory('Travel');
        $article = $this->seedArticle($category, 'Hello Mongo');

        config(['laravel-mongo-auto-sync.use_background_sync' => true]);
        Queue::fake();

        app(ArticleWriter::class)->rename($article, 'Queued title');

        // the article is written at once, the category copy waits for the worker
        $this->assertSame('Queued title', $this->rawDocument('articles', $article->id)['title']['en']);
        $this->assertSame('Hello Mongo', $this->embedded($this->rawDocument('categories', $category->id), 'articles', (string) $article->id)['title']['en']);

        Queue::assertPushed(SyncTargetJob::class, 1);
        $job = Queue::pushedJobs()[SyncTargetJob::class][0]['job'];
        $this->assertSame(Article::class, $job->sourceClass);
        $this->assertSame('categories', $job->method);
        $this->assertSame([(string) $category->id], $job->currentTargetIds);

        // what the queue worker does
        $job->handle();
        $this->assertSame('Queued title', $this->embedded($this->rawDocument('categories', $category->id), 'articles', (string) $article->id)['title']['en']);

        // running the job again is idempotent: still exactly one copy
        $job->handle();
        $this->assertSame([(string) $article->id], $this->refIds($this->rawDocument('categories', $category->id), 'articles'));
    }

    public function test_destroy_without_target_sync_leaves_the_copies(): void
    {
        $category = $this->seedCategory('Travel');
        $article = $this->seedArticle($category);

        Article::find($article->id)->destroyWithSync(false);

        $this->assertNull($this->rawDocument('articles', $article->id));
        $this->assertSame([(string) $article->id], $this->refIds($this->rawDocument('categories', $category->id), 'articles'));
        $this->assertSame(1, Category::count());
    }
}
