<?php

namespace Tests\Feature\Benchmark;

use App\Benchmark\Adapters\MongoAdapter;
use App\Services\ArticleWriter;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use Tests\Concerns\SeedsBlog;
use Tests\TestCase;

/**
 * The benchmark seeds its databases with insertMany for speed. The documents must be the ones
 * the blog writes through laravel-mongo-auto-sync, or the reads would not measure the same thing.
 */
class BulkSeedShapeTest extends TestCase
{
    use SeedsBlog;

    public function test_bulk_documents_match_what_store_with_sync_writes(): void
    {
        $category = $this->seedCategory('Travel');
        $article = app(ArticleWriter::class)->create($this->articleInput($category, 'Hello Mongo'));

        $storedArticle = $this->rawDocument('articles', $article->id);
        $storedCategory = $this->rawDocument('categories', $category->id);

        $categoryDocument = $storedCategory;
        $categoryDocument['_id'] = new ObjectId((string) $category->id);
        $bulk = MongoAdapter::articleDocument(
            new ObjectId((string) $article->id),
            [
                'id' => 1,
                'title' => 'Hello Mongo',
                'slug' => 'hello-mongo-1',
                'excerpt' => $storedArticle['excerpt']['en'],
                'content' => $storedArticle['content']['en'],
                'author' => $storedArticle['author'],
                'media_path' => $storedArticle['media_path'],
                'publication_date' => '2026-03-14 10:00:00',
            ],
            [MongoAdapter::miniCategory($categoryDocument)],
            new UTCDateTime,
            $storedArticle['_sync_epoch'],
        );
        $bulk = $this->normalise($bulk);

        $this->assertSame($this->shape($this->normalise($storedArticle)), $this->shape($bulk));
        $this->assertEquals($this->withoutTimestamps($this->normalise($storedArticle)), $this->withoutTimestamps($bulk));

        // the copy pushed into Category.articles
        $copy = $this->embedded($storedCategory, 'articles', (string) $article->id);
        $this->assertEquals($copy, $this->normalise(MongoAdapter::miniArticle($bulk)));
        $this->assertSame(array_keys($copy), array_keys(MongoAdapter::miniArticle($bulk)));

        // the bookkeeping of laravel-mongo-auto-sync: a new source is at revision 1 with its own incarnation, and the
        // category stamps the copy it holds with the article's revision and incarnation
        $this->assertSame(1, $storedCategory['_sync_revision']);
        $this->assertSame(['_sync_revision' => 1, '_sync_epoch' => MongoAdapter::epochOf(new ObjectId((string) $category->id))], MongoAdapter::sourceStamp(new ObjectId((string) $category->id)));
        $stamp = MongoAdapter::copyStamp(new ObjectId((string) $article->id));
        $this->assertSame(MongoAdapter::epochOf(new ObjectId((string) $article->id)), $stamp['e']);
        $stamp['e'] = $storedArticle['_sync_epoch'];
        $this->assertSame([$stamp], $storedCategory['_sync_refs']);
    }

    /**
     * BSON objects to the array form rawDocument() returns.
     */
    private function normalise(array $document): array
    {
        return \MongoDB\BSON\Document::fromPHP($document)->toPHP(['root' => 'array', 'document' => 'array', 'array' => 'array']);
    }

    /**
     * Field names in order, and the type of every value, recursively.
     */
    private function shape(mixed $value): mixed
    {
        return is_array($value) ? array_map(fn ($v) => $this->shape($v), $value) : get_debug_type($value);
    }

    private function withoutTimestamps(array $document): array
    {
        unset($document['created_at'], $document['updated_at']);

        return $document;
    }
}
