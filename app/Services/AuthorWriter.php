<?php

namespace App\Services;

use App\Models\Author;
use App\Models\AuthorProfile;
use App\Models\Desk;
use App\Models\MiniDesk;
use App\Support\EmbedsOneTargets;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Author writes through laravel-mongo-auto-sync. Every write is a full request (#55): all five relationships are sent.
 * An EmbedsOne or HasOne payload is a JSON list holding one document, or null for none.
 *
 * @phpstan-type AuthorInput array{name: string, desk_id: string|null, website: string, links: list<array{label: string, url: string}>, bio: string}
 */
final class AuthorWriter
{
    /**
     * @param  AuthorInput  $input
     */
    public function create(array $input): Author
    {
        return (new Author)->storeWithSync(new Request, [
            ...$this->fields($input),
            'headed_desk' => null, // a desk head is chosen on the desk (DeskWriter)
            'profile' => json_encode([['bio' => $input['bio']]]),
        ]);
    }

    /**
     * @param  AuthorInput  $input
     */
    public function update(Author $author, array $input): Author
    {
        $author = self::fresh($author);
        $profile = $author->profile()->first();

        return $author->updateWithSync(new Request, [
            ...$this->fields($input),
            // sent back as stored: the desk it heads receives the new name
            'headed_desk' => $this->storedEmbedsOne($author, 'headed_desk'),
            // the same profile document is updated (its id), or one is created
            'profile' => json_encode([array_filter(['id' => $profile?->getKey() === null ? null : (string) $profile->getKey(), 'bio' => $input['bio']], fn ($value) => $value !== null)]),
        ]);
    }

    /**
     * Deletes the author, its copy in its desk (EmbedsMany target) and its profile (onParentDelete: delete).
     * AutoSync does not clear the EmbedsOne Desk.head (see EmbedsOneTargets): that is done here.
     */
    public function delete(Author $author): void
    {
        $author = self::fresh($author);
        $author->destroyWithSync();

        EmbedsOneTargets::clear(Desk::class, 'head', $author->getKey());
    }

    /**
     * AutoSync reads the current links from the instance in memory: always start from the stored document.
     */
    private static function fresh(Author $author): Author
    {
        return Author::findOrFail($author->getKey());
    }

    /**
     * @param  AuthorInput  $input
     * @return array<string, string|null>
     */
    private function fields(array $input): array
    {
        $desk = $input['desk_id'] === null ? null : Desk::findOrFail($input['desk_id']);

        return [
            'name' => $input['name'],
            'slug' => Str::slug($input['name']),
            'desk' => $desk === null ? null : json_encode([MiniDesk::payloadFor($desk)]),
            'website' => $input['website'] === '' ? null : json_encode([['label' => 'Website', 'url' => $input['website']]]),
            'links' => json_encode(array_values(array_map(fn (array $link) => ['label' => $link['label'], 'url' => $link['url']], $input['links']))),
        ];
    }

    private function storedEmbedsOne(Author $author, string $field): ?string
    {
        $stored = $author->getAttributes()[$field] ?? null;

        return is_array($stored) && ($stored['ref_id'] ?? null) !== null ? json_encode([$stored]) : null;
    }
}
