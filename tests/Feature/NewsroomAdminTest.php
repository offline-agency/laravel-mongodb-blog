<?php

namespace Tests\Feature;

use App\Livewire\Admin\AuthorForm;
use App\Livewire\Admin\AuthorTable;
use App\Livewire\Admin\DeskForm;
use App\Livewire\Admin\DeskTable;
use App\Livewire\Admin\NewsroomInspector;
use App\Models\Author;
use App\Models\AuthorProfile;
use App\Models\Desk;
use Livewire\Livewire;
use Tests\Concerns\SeedsBlog;
use Tests\Concerns\SeedsNewsroom;
use Tests\TestCase;

/**
 * The newsroom admin screens (authors and desks) and the public newsroom page.
 */
class NewsroomAdminTest extends TestCase
{
    use SeedsBlog;
    use SeedsNewsroom;

    public function test_guests_are_redirected_to_login(): void
    {
        foreach (['/admin/authors', '/admin/authors/create', '/admin/authors/abc/edit', '/admin/desks', '/admin/desks/create', '/admin/desks/abc/edit'] as $url) {
            $this->get($url)->assertRedirect('/login');
        }
    }

    public function test_every_page_renders_its_livewire_component(): void
    {
        $this->actingAs($this->seedUser());
        $desk = $this->seedDesk('Travel desk');
        $author = $this->seedAuthor('Ada Lovelace', $desk);

        $this->get('/admin/authors')->assertOk()->assertSeeLivewire(AuthorTable::class)->assertSee('Ada Lovelace');
        $this->get('/admin/authors/create')->assertOk()->assertSeeLivewire(AuthorForm::class);
        $this->get("/admin/authors/{$author->id}/edit")->assertOk()->assertSeeLivewire(AuthorForm::class)->assertSeeLivewire(NewsroomInspector::class);
        $this->get('/admin/desks')->assertOk()->assertSeeLivewire(DeskTable::class)->assertSee('Travel desk');
        $this->get('/admin/desks/create')->assertOk()->assertSeeLivewire(DeskForm::class);
        $this->get("/admin/desks/{$desk->id}/edit")->assertOk()->assertSeeLivewire(DeskForm::class)->assertSeeLivewire(NewsroomInspector::class);
    }

    public function test_edit_pages_of_missing_records_return_404(): void
    {
        $this->actingAs($this->seedUser());

        $this->get('/admin/authors/'.str_repeat('a', 24).'/edit')->assertNotFound();
        $this->get('/admin/desks/'.str_repeat('a', 24).'/edit')->assertNotFound();
        $this->get('/admin/desks/not-an-id/edit')->assertNotFound();
    }

    public function test_walkthrough_desks_authors_head_and_move_from_the_admin(): void
    {
        $this->actingAs($this->seedUser());

        foreach (['Travel desk', 'Food desk'] as $name) {
            Livewire::test(DeskForm::class)
                ->set('name', $name)->set('description', 'About '.$name)
                ->call('save')->assertHasNoErrors()->assertRedirect(route('admin.desk-index'));
        }
        $travel = Desk::where('slug', 'travel-desk')->sole();
        $food = Desk::where('slug', 'food-desk')->sole();

        Livewire::test(AuthorForm::class)
            ->set('name', 'Ada Lovelace')
            ->set('desk_id', (string) $travel->id)
            ->set('website', 'https://ada.example')
            ->call('addLink')->set('links.0.label', 'Notes')->set('links.0.url', 'https://ada.example/notes')
            ->set('bio', 'Mathematician')
            ->call('save')->assertHasNoErrors()->assertRedirect(route('admin.author-index'));
        $ada = Author::where('slug', 'ada-lovelace')->sole();

        $this->assertSame([(string) $ada->id], $this->refIds($this->rawDocument('desks', $travel->id), 'authors'));
        $this->assertSame('https://ada.example', $this->rawDocument('authors', $ada->id)['website']['url']);
        $this->assertSame(['Notes'], array_column($this->rawDocument('authors', $ada->id)['links'], 'label'));
        $this->assertSame('Mathematician', AuthorProfile::where('author_id', (string) $ada->id)->sole()->bio);

        // the edit form starts from the stored values
        Livewire::test(AuthorForm::class, ['authorId' => (string) $ada->id])
            ->assertSet('desk_id', (string) $travel->id)
            ->assertSet('website', 'https://ada.example')
            ->assertSet('links', [['label' => 'Notes', 'url' => 'https://ada.example/notes']])
            ->assertSet('bio', 'Mathematician')
            // move to the food desk, drop the link
            ->set('desk_id', (string) $food->id)
            ->call('removeLink', 0)
            ->call('save')->assertHasNoErrors();

        $this->assertSame([], $this->refIds($this->rawDocument('desks', $travel->id), 'authors'));
        $this->assertSame([(string) $ada->id], $this->refIds($this->rawDocument('desks', $food->id), 'authors'));
        $this->assertSame([], $this->rawDocument('authors', $ada->id)['links']);

        // Ada heads the food desk
        Livewire::test(DeskForm::class, ['deskId' => (string) $food->id])
            ->assertSet('name', 'Food desk')
            ->set('head_id', (string) $ada->id)
            ->call('save')->assertHasNoErrors();

        $this->assertSame((string) $food->id, $this->embeddedRef($this->rawDocument('authors', $ada->id), 'headed_desk'));
        Livewire::test(DeskForm::class, ['deskId' => (string) $food->id])->assertSet('head_id', (string) $ada->id);

        // the inspector shows both sides
        Livewire::test(NewsroomInspector::class, ['type' => 'author', 'id' => (string) $ada->id])
            ->assertSee('Food desk')->assertSee('headed_desk')->assertDontSee('stale copy');

        // delete from the lists
        Livewire::test(AuthorTable::class)->call('delete', (string) $ada->id);
        $this->assertNull($this->embeddedRef($this->rawDocument('desks', $food->id), 'head'));
        Livewire::test(DeskTable::class)->call('delete', (string) $travel->id);
        $this->assertNull($this->rawDocument('desks', $travel->id));
    }

    public function test_invalid_input_is_rejected_without_writing(): void
    {
        $this->actingAs($this->seedUser());
        $this->seedAuthor('Ada Lovelace');
        $this->seedDesk('Travel desk');

        Livewire::test(AuthorForm::class)
            ->set('name', 'Ada Lovelace')
            ->set('desk_id', str_repeat('a', 24))
            ->set('website', 'javascript:alert(1)')
            ->call('addLink')->set('links.0.label', '')->set('links.0.url', 'not a url')
            ->call('save')
            ->assertHasErrors(['name', 'desk_id', 'website', 'links.0.label', 'links.0.url']);

        Livewire::test(DeskForm::class)
            ->set('name', 'Travel desk')->set('description', '')->set('head_id', 'nope')
            ->call('save')
            ->assertHasErrors(['name', 'description', 'head_id']);

        $this->assertSame(1, Author::count());
        $this->assertSame(1, Desk::count());
    }

    public function test_the_public_newsroom_page_reads_the_desks_only(): void
    {
        $ada = $this->seedAuthor('Ada Lovelace');
        $desk = $this->seedDesk('Travel desk', $ada);
        $this->seedAuthor('Grace Hopper', $desk);
        $this->seedDesk('Empty desk');

        $this->get('/newsroom')
            ->assertOk()
            ->assertSeeInOrder(['Empty desk', 'No authors yet', 'Travel desk', 'Ada Lovelace', 'Grace Hopper']);
    }
}
