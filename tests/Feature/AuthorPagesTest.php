<?php

namespace Tests\Feature;

use App\Services\AuthorWriter;
use App\Services\DeskWriter;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsBlog;
use Tests\Concerns\SeedsNewsroom;
use Tests\TestCase;

/**
 * The public author pages: /authors and /authors/{slug}.
 */
class AuthorPagesTest extends TestCase
{
    use SeedsBlog;
    use SeedsNewsroom;

    public function test_the_author_list_shows_every_author_with_their_desk(): void
    {
        $desk = $this->seedDesk('Travel desk');
        $this->seedAuthor('Grace Hopper', $desk);
        $this->seedAuthor('Ada Lovelace');

        $this->get('/authors')
            ->assertOk()
            ->assertSeeInOrder(['Ada Lovelace', 'Grace Hopper', 'Travel desk'])
            ->assertSee(route('author-detail', ['ada-lovelace']), false);
    }

    public function test_the_author_page_shows_every_relationship(): void
    {
        $desk = $this->seedDesk('Travel desk');
        $ada = app(AuthorWriter::class)->create($this->authorInput(
            'Ada Lovelace',
            $desk,
            website: 'https://ada.example',
            links: [['label' => 'Notes', 'url' => 'https://ada.example/notes']],
            bio: 'Mathematician & writer',
        ));
        app(DeskWriter::class)->update($desk, $this->deskInput('Travel desk', $ada));

        $this->get('/authors/ada-lovelace')
            ->assertOk()
            ->assertSee('Ada Lovelace')
            ->assertSee('Mathematician &amp; writer', false)       // HasOne profile, escaped
            ->assertSee('Head of Travel desk')                      // EmbedsOne <-> EmbedsOne
            ->assertSee('Member of Travel desk')                    // EmbedsOne -> EmbedsMany
            ->assertSee('href="https://ada.example"', false)        // EmbedsOne, no target
            ->assertSee('href="https://ada.example/notes"', false)  // EmbedsMany, no target
            ->assertSee(route('newsroom').'#travel-desk', false);
    }

    public function test_an_author_without_desk_profile_or_links_still_renders(): void
    {
        $this->seedAuthor('Ada Lovelace');

        $this->get('/authors/ada-lovelace')->assertOk()->assertSee('Ada Lovelace')->assertSee('Not on a desk yet');
    }

    public function test_the_author_page_reads_two_documents(): void
    {
        $this->seedAuthor('Ada Lovelace', $this->seedDesk('Travel desk'));

        $finds = 0;
        DB::connection('mongodb')->listen(function ($query) use (&$finds) {
            $finds++;
        });

        $this->get('/authors/ada-lovelace')->assertOk();

        // the author (desk, website and links embedded) and its profile (HasOne)
        $this->assertSame(2, $finds);
    }

    public function test_unknown_authors_return_404(): void
    {
        $this->get('/authors/nobody')->assertNotFound();
    }

    public function test_the_newsroom_links_to_the_author_pages(): void
    {
        $ada = $this->seedAuthor('Ada Lovelace');
        $desk = $this->seedDesk('Travel desk', $ada);
        $this->seedAuthor('Grace Hopper', $desk);

        $this->get('/newsroom')
            ->assertOk()
            ->assertSee('id="travel-desk"', false)
            ->assertSee(route('author-detail', ['ada-lovelace']), false)
            ->assertSee(route('author-detail', ['grace-hopper']), false);
    }
}
