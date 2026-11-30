<?php

namespace Database\Seeders;

use App\Services\AuthorWriter;
use App\Services\DeskWriter;
use Illuminate\Database\Seeder;

/**
 * Three desks and seven authors, written through AuthorWriter and DeskWriter: every newsroom relationship
 * (EmbedsOne, EmbedsMany, both target types, no target, HasOne) holds data after db:seed.
 */
class NewsroomSeeder extends Seeder
{
    public const DESKS = [
        'Travel desk' => ['Trips, places and the people who live there.', 'Ada Lovelace', ['Grace Hopper', 'Alan Turing']],
        'Food desk' => ['Recipes, markets and kitchens.', 'Hedy Lamarr', ['Linus Torvalds']],
        'Science desk' => ['Research explained.', null, ['Katherine Johnson', 'Tim Berners-Lee']],
    ];

    public function run(DeskWriter $desks, AuthorWriter $authors): void
    {
        foreach (self::DESKS as $deskName => [$description, $headName, $memberNames]) {
            $desk = $desks->create(['name' => $deskName, 'description' => $description, 'head_id' => null]);

            $head = null;
            foreach (array_filter([$headName, ...$memberNames]) as $name) {
                $slug = \Illuminate\Support\Str::slug($name);
                $author = $authors->create([
                    'name' => $name,
                    'desk_id' => (string) $desk->getKey(),
                    'website' => "https://{$slug}.example",
                    'links' => [['label' => 'Articles', 'url' => "https://{$slug}.example/articles"], ['label' => 'Talks', 'url' => "https://{$slug}.example/talks"]],
                    'bio' => "{$name} writes for the ".strtolower($deskName).'.',
                ]);
                $head ??= $name === $headName ? $author : null;
            }

            if ($head !== null) {
                $desks->update($desk, ['name' => $deskName, 'description' => $description, 'head_id' => (string) $head->getKey()]);
            }
        }
    }
}
