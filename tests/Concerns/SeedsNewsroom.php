<?php

namespace Tests\Concerns;

use App\Models\Author;
use App\Models\Desk;
use App\Services\AuthorWriter;
use App\Services\DeskWriter;

/**
 * Newsroom fixtures, written the same way the admin writes them. Use together with SeedsBlog (raw reads).
 */
trait SeedsNewsroom
{
    protected function seedDesk(string $name = 'Travel desk', ?Author $head = null): Desk
    {
        return app(DeskWriter::class)->create($this->deskInput($name, $head));
    }

    protected function seedAuthor(string $name = 'Ada Lovelace', ?Desk $desk = null): Author
    {
        return app(AuthorWriter::class)->create($this->authorInput($name, $desk));
    }

    /**
     * @return array{name: string, description: string, head_id: string|null}
     */
    protected function deskInput(string $name, ?Author $head = null): array
    {
        return ['name' => $name, 'description' => 'About '.$name, 'head_id' => $head === null ? null : (string) $head->getKey()];
    }

    /**
     * @param  list<array{label: string, url: string}>  $links
     * @return array{name: string, desk_id: string|null, website: string, links: list<array{label: string, url: string}>, bio: string}
     */
    protected function authorInput(string $name, ?Desk $desk = null, string $website = '', array $links = [], string $bio = ''): array
    {
        return [
            'name' => $name,
            'desk_id' => $desk === null ? null : (string) $desk->getKey(),
            'website' => $website,
            'links' => $links,
            'bio' => $bio,
        ];
    }

    /**
     * The ref_id of an EmbedsOne in a raw document, or null when it is empty (null, missing or all-null).
     *
     * @param  array<string, mixed>|null  $document
     */
    protected function embeddedRef(?array $document, string $field): ?string
    {
        $ref = $document[$field]['ref_id'] ?? null;

        return $ref === null ? null : (string) $ref;
    }
}
