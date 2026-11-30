<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;

/**
 * Clears EmbedsOne copies that laravel-mongo-auto-sync leaves behind.
 *
 * The synchronous target sync writes and refreshes an EmbedsOne target, but it only removes
 * EmbedsMany copies (RelationshipMongoTrait::batchHandleSubTarget). When a link held in an
 * EmbedsOne target is broken (a desk changes head, a desk or an author is deleted), the old
 * copy stays. The queued SyncTargetJob does remove it; this class does the same for the
 * synchronous path, with one atomic update that only touches documents still pointing at the source.
 */
final class EmbedsOneTargets
{
    /**
     * @param  class-string<Model>  $model
     */
    public static function clear(string $model, string $field, mixed $sourceId, mixed $exceptId = null): void
    {
        $refIds = SyncHelper::idVariants($sourceId === null ? null : (string) $sourceId);
        if ($refIds === []) {
            return;
        }

        $query = $model::query()->whereIn($field.'.ref_id', $refIds);
        if ($exceptId !== null) {
            $query->where('_id', '!=', $exceptId);
        }

        $query->update([$field => null]);
    }
}
