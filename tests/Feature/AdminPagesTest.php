<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use Tests\Concerns\SeedsBlog;
use Tests\TestCase;

class AdminPagesTest extends TestCase
{
    use SeedsBlog;

    public function test_guests_are_redirected_to_login_from_every_admin_route(): void
    {
        $this->get('/admin')->assertRedirect('/login');
        $this->get('/admin/dashboard')->assertRedirect('/login');
        $this->get('/admin/articles')->assertRedirect('/login');
        $this->get('/admin/articles/create')->assertRedirect('/login');
        $this->get('/admin/articles/abc/edit')->assertRedirect('/login');
        $this->post('/admin/articles/store')->assertRedirect('/login');
        $this->post('/admin/articles/abc')->assertRedirect('/login');
        $this->post('/admin/articles/abc/delete')->assertRedirect('/login');
        $this->get('/admin/categories')->assertRedirect('/login');
        $this->get('/admin/categories/create')->assertRedirect('/login');
        $this->get('/admin/categories/abc/edit')->assertRedirect('/login');
        $this->post('/admin/categories/store')->assertRedirect('/login');
        $this->post('/admin/categories/abc')->assertRedirect('/login');
        $this->post('/admin/categories/abc/delete')->assertRedirect('/login');
        $this->get('/admin/sync')->assertRedirect('/login');
        $this->get('/admin/admin/categories')->assertRedirect('/login');
    }

    public function test_the_admin_root_redirects_to_the_dashboard(): void
    {
        $this->actingAs($this->seedUser())
            ->get('/admin')
            ->assertRedirect('/admin/dashboard');
    }

    public function test_dashboard_shows_the_counters(): void
    {
        $user = $this->seedUser();
        $this->seedArticle($this->seedCategory('Travel'));

        $this->actingAs($user)
            ->get('/admin/dashboard')
            ->assertOk()
            ->assertViewHas('users_counter', 1)
            ->assertViewHas('categories_counter', 1)
            ->assertViewHas('articles_counter', 1)
            ->assertSee('Synchronous');
    }

    public function test_dashboard_counts_the_newsroom_and_shows_the_sync_queue(): void
    {
        $user = $this->seedUser();
        $desk = app(\App\Services\DeskWriter::class)->create(['name' => 'Travel desk', 'description' => 'x', 'head_id' => null]);
        app(\App\Services\AuthorWriter::class)->create(['name' => 'Ada Lovelace', 'desk_id' => (string) $desk->id, 'website' => '', 'links' => [], 'bio' => '']);
        $category = $this->seedCategory('Travel');
        $this->seedArticle($category);
        config(['laravel-mongo-auto-sync.queue_connection' => 'mongodb']);
        \Illuminate\Support\Facades\Artisan::call('mongo-sync:sync-collection', ['model' => \App\Models\Category::class]);

        $this->actingAs($user)
            ->get('/admin/dashboard')
            ->assertOk()
            ->assertViewHas('authors_counter', 1)
            ->assertViewHas('desks_counter', 1)
            ->assertViewHas('queue', fn (array $queue) => $queue['pending'] === 1)
            ->assertSee('1 sync job waiting')
            // the walkthrough, in order, each step linked to its screen
            ->assertSeeInOrder([route('admin.article-create'), route('admin.article-index'), route('admin.sync'), route('admin.desk-index'), route('author-list')], false)
            ->assertSee(route('newsroom'), false);
    }

    public function test_every_admin_page_renders_its_livewire_component(): void
    {
        $user = $this->seedUser();
        $category = $this->seedCategory('Travel');
        $article = $this->seedArticle($category, 'Hello Mongo');

        $this->actingAs($user);

        $this->get('/admin/articles')->assertOk()->assertSeeLivewire('admin.article-table')->assertSee('Hello Mongo');
        $this->get('/admin/articles/create')->assertOk()->assertSeeLivewire('admin.article-form')->assertSee('Travel');
        $this->get('/admin/articles/'.$article->id.'/edit')->assertOk()
            ->assertSeeLivewire('admin.article-form')
            ->assertSeeLivewire('admin.projection-inspector')
            ->assertSee('Hello Mongo');
        $this->get('/admin/categories')->assertOk()->assertSeeLivewire('admin.category-table')->assertSee('Travel');
        $this->get('/admin/categories/create')->assertOk()->assertSeeLivewire('admin.category-form');
        $this->get('/admin/categories/'.$category->id.'/edit')->assertOk()->assertSeeLivewire('admin.category-form')->assertSee('About Travel');
        $this->get('/admin/sync')->assertOk()->assertSeeLivewire('admin.sync-health');
    }

    public function test_edit_pages_of_missing_records_return_404(): void
    {
        $this->actingAs($this->seedUser());

        $this->get('/admin/articles/aaaaaaaaaaaaaaaaaaaaaaaa/edit')->assertNotFound();
        $this->get('/admin/categories/aaaaaaaaaaaaaaaaaaaaaaaa/edit')->assertNotFound();
        $this->get('/admin/categories/not-an-id/edit')->assertNotFound();
    }

    public function test_the_category_urls_of_the_previous_demo_still_work(): void
    {
        $this->actingAs($this->seedUser());
        $category = $this->seedCategory('Travel');

        $this->get('/admin/admin/categories')->assertStatus(301)->assertRedirect('/admin/categories');
        $this->get('/admin/admin/categories/create')->assertStatus(301)->assertRedirect('/admin/categories/create');
        $this->post('/admin/admin/categories/store')->assertStatus(308)->assertRedirect('/admin/categories/store');
        $this->post('/admin/admin/categories/'.$category->id.'/delete')
            ->assertStatus(308)
            ->assertRedirect('/admin/categories/'.$category->id.'/delete');
    }

    public function test_admin_routes_keep_their_names(): void
    {
        $this->assertSame(url('/admin/dashboard'), route('admin.dashboard'));
        $this->assertSame(url('/admin/articles'), route('admin.article-index'));
        $this->assertSame(url('/admin/articles/create'), route('admin.article-create'));
        $this->assertSame(url('/admin/articles/store'), route('admin.article-store'));
        $this->assertSame(url('/admin/articles/1/edit'), route('admin.article-edit', ['id' => 1]));
        $this->assertSame(url('/admin/articles/1'), route('admin.article-update', ['id' => 1]));
        $this->assertSame(url('/admin/articles/1/delete'), route('admin.article-destroy', ['id' => 1]));
        $this->assertSame(url('/admin/categories'), route('admin.category-index'));
        $this->assertSame(url('/admin/categories/create'), route('admin.category-create'));
        $this->assertSame(url('/admin/categories/store'), route('admin.category-store'));
        $this->assertSame(url('/admin/categories/1/edit'), route('admin.category-edit', ['id' => 1]));
        $this->assertSame(url('/admin/categories/1'), route('admin.category-update', ['id' => 1]));
        $this->assertSame(url('/admin/categories/1/delete'), route('admin.category-destroy', ['id' => 1]));
        $this->assertSame(url('/admin/sync'), route('admin.sync'));
    }

    public function test_the_sidebar_links_to_the_walkthrough_screens(): void
    {
        $this->actingAs($this->seedUser())
            ->get('/admin/dashboard')
            ->assertSee(route('admin.article-index'), false)
            ->assertSee(route('admin.article-create'), false)
            ->assertSee(route('admin.category-index'), false)
            ->assertSee(route('admin.category-create'), false)
            ->assertSee(route('admin.sync'), false)
            ->assertSee(route('admin.author-index'), false)
            ->assertSee(route('admin.desk-index'), false);
    }

    public function test_counts_are_unchanged_by_reading_admin_pages(): void
    {
        $this->actingAs($this->seedUser());
        $this->seedArticle($this->seedCategory('Travel'));

        $this->get('/admin/articles')->assertOk();
        $this->get('/admin/categories')->assertOk();

        $this->assertSame(1, Article::count());
        $this->assertSame(1, Category::count());
    }
}
