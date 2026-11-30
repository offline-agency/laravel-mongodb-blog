<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indexes of the newsroom collections (authors, desks, author_profiles). Kept apart from
 * App\Support\BlogIndexes, which the benchmark also creates in its own databases.
 */
return new class extends Migration
{
    protected $connection = 'mongodb';

    /**
     * @var array<string, list<array{key: array<string, int>, name: string, unique?: bool}>>
     */
    private const INDEXES = [
        'authors' => [
            ['key' => ['slug' => 1], 'name' => 'slug_unique', 'unique' => true],
            // which authors hold a copy of this desk? (EmbedsOne targets cleared by the writers, inspector)
            ['key' => ['desk.ref_id' => 1], 'name' => 'desk_copies'],
            ['key' => ['headed_desk.ref_id' => 1], 'name' => 'headed_desk_copies'],
        ],
        'desks' => [
            ['key' => ['slug' => 1], 'name' => 'slug_unique', 'unique' => true],
            ['key' => ['authors.ref_id' => 1], 'name' => 'author_copies'],
            ['key' => ['head.ref_id' => 1], 'name' => 'head_copies'],
        ],
        'author_profiles' => [
            // HasOne: at most one profile per author
            ['key' => ['author_id' => 1], 'name' => 'author_unique', 'unique' => true],
        ],
    ];

    public function up(): void
    {
        $database = DB::connection('mongodb')->getDatabase();
        foreach (self::INDEXES as $collection => $indexes) {
            $database->selectCollection($collection)->createIndexes($indexes);
        }
    }

    public function down(): void
    {
        $database = DB::connection('mongodb')->getDatabase();
        foreach (self::INDEXES as $collection => $indexes) {
            foreach ($indexes as $index) {
                try {
                    $database->selectCollection($collection)->dropIndex($index['name']);
                } catch (\MongoDB\Driver\Exception\CommandException) {
                    // already absent
                }
            }
        }
    }
};
