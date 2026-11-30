<?php

namespace App\Services;

use App\Models\Author;
use App\Models\Desk;
use App\Models\MiniAuthor;
use App\Support\EmbedsOneTargets;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Desk writes through laravel-mongo-auto-sync.
 *
 * @phpstan-type DeskInput array{name: string, description: string, head_id: string|null}
 */
final class DeskWriter
{
    /**
     * @param  DeskInput  $input
     */
    public function create(array $input): Desk
    {
        $desk = (new Desk)->storeWithSync(new Request, [
            ...$this->fields($input),
            'authors' => json_encode([]), // members join from the author form (AuthorWriter)
        ]);

        $this->keepHeadOneToOne($desk, null, $input['head_id']);

        return $desk;
    }

    /**
     * A partial request: the member list is not sent, so it stays as it is, and every member
     * receives the new name in its MiniDesk copy.
     *
     * @param  DeskInput  $input
     */
    public function update(Desk $desk, array $input): Desk
    {
        $desk = self::fresh($desk);
        $previousHead = $desk->getAttributes()['head']['ref_id'] ?? null;

        $desk = $desk->updateWithSync(new Request, $this->fields($input), ['request_type' => 'partial']);

        $this->keepHeadOneToOne($desk, $previousHead, $input['head_id']);

        return $desk;
    }

    /**
     * Deletes the desk. AutoSync does not clear the EmbedsOne copies on the authors (see EmbedsOneTargets),
     * so the members' desk and the head's headed_desk are cleared here.
     */
    public function delete(Desk $desk): void
    {
        $desk = self::fresh($desk);
        $desk->destroyWithSync();

        EmbedsOneTargets::clear(Author::class, 'desk', $desk->getKey());
        EmbedsOneTargets::clear(Author::class, 'headed_desk', $desk->getKey());
    }

    /**
     * Desk.head and Author.headed_desk are one-to-one: the previous head no longer heads this desk,
     * and the new head no longer heads any other desk.
     */
    private function keepHeadOneToOne(Desk $desk, mixed $previousHead, ?string $newHead): void
    {
        if ($previousHead !== null && (string) $previousHead !== $newHead) {
            Author::query()->whereKey((string) $previousHead)->where('headed_desk.ref_id', (string) $desk->getKey())->update(['headed_desk' => null]);
        }

        if ($newHead !== null) {
            EmbedsOneTargets::clear(Desk::class, 'head', $newHead, exceptId: $desk->getKey());
        }
    }

    private static function fresh(Desk $desk): Desk
    {
        return Desk::findOrFail($desk->getKey());
    }

    /**
     * @param  DeskInput  $input
     * @return array<string, string|null>
     */
    private function fields(array $input): array
    {
        $head = $input['head_id'] === null ? null : Author::findOrFail($input['head_id']);

        return [
            'name' => $input['name'],
            'slug' => Str::slug($input['name']),
            'description' => $input['description'],
            'head' => $head === null ? null : json_encode([MiniAuthor::payloadFor($head)]),
        ];
    }
}
