<?php

use App\Support\BlogIndexes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MongoDB needs no schema: collections are created on first write. This migration only adds
 * the indexes used by the blog's pages (see App\Support\BlogIndexes).
 */
return new class extends Migration
{
    protected $connection = 'mongodb';

    public function up(): void
    {
        BlogIndexes::create(DB::connection('mongodb')->getDatabase());
    }

    public function down(): void
    {
        BlogIndexes::drop(DB::connection('mongodb')->getDatabase());
    }
};
