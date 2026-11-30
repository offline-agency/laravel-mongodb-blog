<?php

namespace Tests\Feature;

use Tests\Concerns\SeedsBlog;
use Tests\TestCase;

/**
 * /admin/docs renders the repository's own Markdown documentation.
 */
class DocsPageTest extends TestCase
{
    use SeedsBlog;

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/admin/docs')->assertRedirect('/login');
        $this->get('/admin/docs/benchmark-method')->assertRedirect('/login');
    }

    public function test_the_overview_renders_the_readme_with_a_table_of_contents(): void
    {
        $this->actingAs($this->seedUser())
            ->get('/admin/docs')
            ->assertOk()
            // table of contents first, then the sections with matching anchors
            ->assertSeeInOrder(['href="#every-relationship-type"', 'id="every-relationship-type"'], false)
            ->assertSee('<table', false)
            // links between documents stay in the app, screenshots come from public/
            ->assertSee('href="'.route('admin.docs', 'benchmark-method').'"', false)
            ->assertSee('href="'.route('admin.docs', 'benchmark-results').'"', false)
            ->assertSee('src="'.asset('images/screenshots/dashboard.png').'"', false)
            // other repository files open on GitHub
            ->assertSee('href="https://github.com/offline-agency/laravel-mongodb-blog/blob/main/CONTRIBUTING.md"', false)
            // raw HTML in the Markdown is escaped
            ->assertDontSee('<token>', false);
    }

    public function test_every_document_renders(): void
    {
        $this->actingAs($this->seedUser());

        $this->get('/admin/docs/benchmark-method')->assertOk()->assertSee('href="'.route('admin.docs', 'benchmark-results').'"', false);
        $this->get('/admin/docs/benchmark-results')->assertOk()->assertSee('<table', false);
    }

    public function test_only_the_listed_documents_can_be_opened(): void
    {
        $this->actingAs($this->seedUser());

        $this->get('/admin/docs/memory-upgrade')->assertNotFound();
        $this->get('/admin/docs/..%2F.env')->assertNotFound();
    }

    public function test_the_dashboard_and_the_sidebar_link_to_the_docs(): void
    {
        $this->actingAs($this->seedUser())
            ->get('/admin/dashboard')
            ->assertSee('href="'.route('admin.docs').'"', false);
    }
}
