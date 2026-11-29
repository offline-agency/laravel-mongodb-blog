<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use MongoDB\Operation\FindOneAndUpdate;

/**
 * Allocates the public article number (autoincrement_id) used in slugs.
 *
 * laravel-mongo-auto-sync 4.0 removed getAID(), which read the last article and added one:
 * two concurrent writers could get the same number. A counter document updated with $inc is
 * atomic. The first call seeds it from the highest stored number, so existing demo data and
 * documents created before this counter keep unique numbers.
 */
final class ArticleNumber
{
    private const COUNTER = 'articles';

    public static function next(): int
    {
        $database = DB::connection('mongodb')->getDatabase();
        $counters = $database->selectCollection('counters');

        if ($counters->countDocuments(['_id' => self::COUNTER], ['limit' => 1]) === 0) {
            $highest = $database->selectCollection('articles')->findOne(
                [],
                ['sort' => ['autoincrement_id' => -1], 'projection' => ['autoincrement_id' => 1]],
            );

            // $max is idempotent: concurrent first calls agree on the same starting point.
            $counters->updateOne(
                ['_id' => self::COUNTER],
                ['$max' => ['seq' => (int) ($highest['autoincrement_id'] ?? 0)]],
                ['upsert' => true],
            );
        }

        $counter = $counters->findOneAndUpdate(
            ['_id' => self::COUNTER],
            ['$inc' => ['seq' => 1]],
            ['upsert' => true, 'returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER],
        );

        return (int) $counter['seq'];
    }
}
