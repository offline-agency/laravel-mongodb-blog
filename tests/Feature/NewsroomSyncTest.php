<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\AuthorProfile;
use App\Models\Desk;
use App\Services\AuthorWriter;
use App\Services\DeskWriter;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\SeedsBlog;
use Tests\Concerns\SeedsNewsroom;
use Tests\TestCase;

/**
 * The relationship types that Article and Category do not use, on the newsroom models.
 * Every assertion reads both documents back from MongoDB.
 */
class NewsroomSyncTest extends TestCase
{
    use SeedsBlog;
    use SeedsNewsroom;

    // EmbedsOne -> EmbedsMany target: Author.desk / Desk.authors

    public function test_an_author_joins_a_desk_and_is_copied_into_its_member_list(): void
    {
        $desk = $this->seedDesk('Travel desk');
        $author = $this->seedAuthor('Ada Lovelace', $desk);

        $authorDocument = $this->rawDocument('authors', $author->id);
        $this->assertSame((string) $desk->id, $this->embeddedRef($authorDocument, 'desk'));
        $this->assertSame('Travel desk', $authorDocument['desk']['name']);

        $this->assertSame([(string) $author->id], $this->refIds($this->rawDocument('desks', $desk->id), 'authors'));
        $this->assertSame('Ada Lovelace', $this->embedded($this->rawDocument('desks', $desk->id), 'authors', (string) $author->id)['name']);
    }

    public function test_moving_an_author_removes_the_copy_from_the_old_desk(): void
    {
        $travel = $this->seedDesk('Travel desk');
        $food = $this->seedDesk('Food desk');
        $author = $this->seedAuthor('Ada Lovelace', $travel);
        $colleague = $this->seedAuthor('Grace Hopper', $travel);

        app(AuthorWriter::class)->update($author, $this->authorInput('Ada Lovelace', $food));

        $this->assertSame((string) $food->id, $this->embeddedRef($this->rawDocument('authors', $author->id), 'desk'));
        $this->assertSame([(string) $colleague->id], $this->refIds($this->rawDocument('desks', $travel->id), 'authors'));
        $this->assertSame([(string) $author->id], $this->refIds($this->rawDocument('desks', $food->id), 'authors'));
    }

    public function test_an_author_can_leave_every_desk(): void
    {
        $desk = $this->seedDesk('Travel desk');
        $author = $this->seedAuthor('Ada Lovelace', $desk);

        app(AuthorWriter::class)->update($author, $this->authorInput('Ada Lovelace', null));

        $this->assertNull($this->embeddedRef($this->rawDocument('authors', $author->id), 'desk'));
        $this->assertSame([], $this->refIds($this->rawDocument('desks', $desk->id), 'authors'));
    }

    // EmbedsMany -> EmbedsOne target: Desk.authors / Author.desk

    public function test_renaming_a_desk_updates_the_copy_in_every_member(): void
    {
        $desk = $this->seedDesk('Travel desk');
        $ada = $this->seedAuthor('Ada Lovelace', $desk);
        $grace = $this->seedAuthor('Grace Hopper', $desk);

        app(DeskWriter::class)->update($desk, $this->deskInput('Journeys desk'));

        foreach ([$ada, $grace] as $author) {
            $copy = $this->rawDocument('authors', $author->id)['desk'];
            $this->assertSame('Journeys desk', $copy['name']);
            $this->assertSame('journeys-desk', $copy['slug']);
        }
        $this->assertSame([(string) $ada->id, (string) $grace->id], $this->refIds($this->rawDocument('desks', $desk->id), 'authors'));
    }

    public function test_renaming_an_author_updates_the_member_copy_in_the_desk(): void
    {
        $desk = $this->seedDesk('Travel desk');
        $author = $this->seedAuthor('Ada Lovelace', $desk);

        app(AuthorWriter::class)->update($author, $this->authorInput('Ada King', $desk));

        $copy = $this->embedded($this->rawDocument('desks', $desk->id), 'authors', (string) $author->id);
        $this->assertSame('Ada King', $copy['name']);
        $this->assertSame('ada-king', $copy['slug']);
    }

    // EmbedsOne <-> EmbedsOne: Desk.head / Author.headed_desk

    public function test_a_desk_head_is_stored_on_both_sides(): void
    {
        $author = $this->seedAuthor('Ada Lovelace');
        $desk = $this->seedDesk('Travel desk', $author);

        $this->assertSame((string) $author->id, $this->embeddedRef($this->rawDocument('desks', $desk->id), 'head'));
        $headed = $this->rawDocument('authors', $author->id)['headed_desk'];
        $this->assertSame((string) $desk->id, (string) $headed['ref_id']);
        $this->assertSame('Travel desk', $headed['name']);
    }

    public function test_changing_the_head_clears_the_previous_head(): void
    {
        $ada = $this->seedAuthor('Ada Lovelace');
        $grace = $this->seedAuthor('Grace Hopper');
        $desk = $this->seedDesk('Travel desk', $ada);

        app(DeskWriter::class)->update($desk, $this->deskInput('Travel desk', $grace));

        $this->assertSame((string) $grace->id, $this->embeddedRef($this->rawDocument('desks', $desk->id), 'head'));
        $this->assertSame((string) $desk->id, $this->embeddedRef($this->rawDocument('authors', $grace->id), 'headed_desk'));
        $this->assertNull($this->embeddedRef($this->rawDocument('authors', $ada->id), 'headed_desk'), 'Ada no longer heads the desk');
    }

    public function test_removing_the_head_clears_both_sides(): void
    {
        $ada = $this->seedAuthor('Ada Lovelace');
        $desk = $this->seedDesk('Travel desk', $ada);

        app(DeskWriter::class)->update($desk, $this->deskInput('Travel desk', null));

        $this->assertNull($this->embeddedRef($this->rawDocument('desks', $desk->id), 'head'));
        $this->assertNull($this->embeddedRef($this->rawDocument('authors', $ada->id), 'headed_desk'));
    }

    public function test_an_author_heads_at_most_one_desk(): void
    {
        $ada = $this->seedAuthor('Ada Lovelace');
        $travel = $this->seedDesk('Travel desk', $ada);

        $food = $this->seedDesk('Food desk', $ada);

        $this->assertSame((string) $food->id, $this->embeddedRef($this->rawDocument('authors', $ada->id), 'headed_desk'));
        $this->assertSame((string) $ada->id, $this->embeddedRef($this->rawDocument('desks', $food->id), 'head'));
        $this->assertNull($this->embeddedRef($this->rawDocument('desks', $travel->id), 'head'), 'the travel desk lost its head');
    }

    public function test_renaming_the_head_updates_the_desk_and_renaming_the_desk_updates_the_head(): void
    {
        $ada = $this->seedAuthor('Ada Lovelace');
        $desk = $this->seedDesk('Travel desk', $ada);

        app(AuthorWriter::class)->update($ada, $this->authorInput('Ada King'));
        $this->assertSame('Ada King', $this->rawDocument('desks', $desk->id)['head']['name']);

        app(DeskWriter::class)->update($desk, $this->deskInput('Journeys desk', Author::find($ada->id)));
        $this->assertSame('Journeys desk', $this->rawDocument('authors', $ada->id)['headed_desk']['name']);
    }

    // deletes

    public function test_deleting_an_author_removes_every_copy_and_the_profile(): void
    {
        $desk = $this->seedDesk('Travel desk');
        $ada = app(AuthorWriter::class)->create($this->authorInput('Ada Lovelace', $desk, bio: 'Mathematician'));
        $grace = $this->seedAuthor('Grace Hopper', $desk);
        app(DeskWriter::class)->update($desk, $this->deskInput('Travel desk', $ada));

        app(AuthorWriter::class)->delete(Author::find($ada->id));

        $this->assertNull($this->rawDocument('authors', $ada->id));
        $deskDocument = $this->rawDocument('desks', $desk->id);
        $this->assertSame([(string) $grace->id], $this->refIds($deskDocument, 'authors'));
        $this->assertNull($this->embeddedRef($deskDocument, 'head'), 'the desk has no head any more');
        $this->assertSame(0, AuthorProfile::where('author_id', (string) $ada->id)->count());
    }

    public function test_deleting_a_desk_clears_it_from_its_members_and_its_head(): void
    {
        $desk = $this->seedDesk('Travel desk');
        $other = $this->seedDesk('Food desk');
        $ada = $this->seedAuthor('Ada Lovelace', $desk);
        $grace = $this->seedAuthor('Grace Hopper', $other);
        app(DeskWriter::class)->update($desk, $this->deskInput('Travel desk', $grace));

        app(DeskWriter::class)->delete(Desk::find($desk->id));

        $this->assertNull($this->rawDocument('desks', $desk->id));
        $this->assertNull($this->embeddedRef($this->rawDocument('authors', $ada->id), 'desk'));
        $graceDocument = $this->rawDocument('authors', $grace->id);
        $this->assertNull($this->embeddedRef($graceDocument, 'headed_desk'));
        $this->assertSame((string) $other->id, $this->embeddedRef($graceDocument, 'desk'), 'membership of another desk is kept');
    }

    // EmbedsOne and EmbedsMany without target

    public function test_website_and_links_live_inside_the_author_only(): void
    {
        $author = app(AuthorWriter::class)->create($this->authorInput(
            'Ada Lovelace',
            website: 'https://ada.example',
            links: [['label' => 'Notes', 'url' => 'https://ada.example/notes'], ['label' => 'Talks', 'url' => 'https://ada.example/talks']],
        ));

        $document = $this->rawDocument('authors', $author->id);
        $this->assertSame(['label' => 'Website', 'url' => 'https://ada.example'], array_intersect_key($document['website'], ['label' => 1, 'url' => 1]));
        $this->assertSame(['Notes', 'Talks'], array_column($document['links'], 'label'));

        app(AuthorWriter::class)->update($author, $this->authorInput(
            'Ada Lovelace',
            links: [['label' => 'Talks', 'url' => 'https://ada.example/talks']],
        ));

        $document = $this->rawDocument('authors', $author->id);
        $this->assertNull($document['website']['url'] ?? null);
        $this->assertSame(['Talks'], array_column($document['links'], 'label'));
    }

    // HasOne

    public function test_the_profile_is_a_separate_document_updated_in_place(): void
    {
        $author = app(AuthorWriter::class)->create($this->authorInput('Ada Lovelace', bio: 'Mathematician'));

        $profile = AuthorProfile::where('author_id', (string) $author->id)->sole();
        $this->assertSame('Mathematician', $profile->bio);
        $this->assertArrayNotHasKey('bio', $this->rawDocument('authors', $author->id));

        app(AuthorWriter::class)->update($author, $this->authorInput('Ada Lovelace', bio: 'Mathematician and writer'));

        $updated = AuthorProfile::where('author_id', (string) $author->id)->sole();
        $this->assertSame((string) $profile->id, (string) $updated->id, 'same document, updated in place');
        $this->assertSame('Mathematician and writer', $updated->bio);
        $this->assertSame('Mathematician and writer', Author::find($author->id)->profile->bio);
    }

    // every link is consistent for the package's own analyser

    public function test_the_analyser_finds_no_anomaly_after_moves_head_changes_and_deletes(): void
    {
        $travel = $this->seedDesk('Travel desk');
        $food = $this->seedDesk('Food desk');
        $ada = $this->seedAuthor('Ada Lovelace', $travel);
        $grace = $this->seedAuthor('Grace Hopper', $travel);
        $linus = $this->seedAuthor('Linus', $food);

        $desks = app(DeskWriter::class);
        $authors = app(AuthorWriter::class);
        $desks->update($travel, $this->deskInput('Travel desk', $ada));
        $desks->update(Desk::find($travel->id), $this->deskInput('Travel desk', $grace));
        $desks->update($food, $this->deskInput('Food desk', $grace));
        $authors->update(Author::find($ada->id), $this->authorInput('Ada Lovelace', $food));
        $authors->delete(Author::find($linus->id));
        $desks->update(Desk::find($travel->id), $this->deskInput('Travel and places'));

        $this->assertSame(0, Artisan::call('mongo-sync:analyse'), Artisan::output());
    }
}
