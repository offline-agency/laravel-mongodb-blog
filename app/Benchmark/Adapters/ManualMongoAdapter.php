<?php

namespace App\Benchmark\Adapters;

use App\Services\ArticleWriter;
use Carbon\CarbonImmutable;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Operation\FindOneAndUpdate;

/**
 * The same two embedded projections, maintained by hand with plain driver operations.
 *
 * Each method performs the inverse writes itself (Category.articles), inside the timed call.
 */
final class ManualMongoAdapter extends MongoAdapter
{
    private const MINI_CATEGORY = ['_id' => 1, 'name' => 1, 'slug' => 1, 'description' => 1, 'media_path' => 1];

    private const MINI_ARTICLE = ['_id' => 1, 'title' => 1, 'excerpt' => 1, 'content' => 1, 'autoincrement_id' => 1, 'publication_date' => 1, 'slug' => 1];

    public function name(): string
    {
        return 'mongodb_manual';
    }

    public function description(): string
    {
        return 'MongoDB, the same documents and copies maintained with hand-written laravel-mongodb/driver calls (no package)';
    }

    public function createArticle(array $article): void
    {
        $database = $this->database();
        $now = new UTCDateTime;

        $counter = $database->selectCollection('counters')->findOneAndUpdate(
            ['_id' => 'articles'],
            ['$inc' => ['seq' => 1]],
            ['returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER] + self::TYPEMAP,
        );
        $number = (int) $counter['seq'];

        $categoryIds = array_map(fn (string $slug) => new ObjectId($this->categoryIds[$slug]), $article['categories']);
        $categories = [];
        foreach ($database->selectCollection('categories')->find(['_id' => ['$in' => $categoryIds]], ['projection' => self::MINI_CATEGORY] + self::TYPEMAP) as $category) {
            $categories[(string) $category['_id']] = $category;
        }

        $id = new ObjectId;
        $document = self::articleDocument($id, ['id' => $number, 'slug' => ArticleWriter::slug($article['title'], $number)] + $article, array_map(
            fn (ObjectId $categoryId) => self::miniCategory($categories[(string) $categoryId]),
            $categoryIds,
        ), $now);
        $database->selectCollection('articles')->insertOne($document);

        $database->selectCollection('categories')->updateMany(
            ['_id' => ['$in' => $categoryIds]],
            ['$push' => ['articles' => self::miniArticle($document)], '$set' => ['updated_at' => $now]],
        );

        $this->articleIds[$number] = (string) $id;
    }

    public function renameArticle(array $rename): void
    {
        $database = $this->database();
        $ref = $this->articleIds[$rename['id']];
        $now = new UTCDateTime;

        $database->selectCollection('articles')->updateOne(
            ['_id' => new ObjectId($ref)],
            ['$set' => ['title.en' => $rename['title'], 'slug.en' => $rename['slug'], 'updated_at' => $now]],
        );
        $database->selectCollection('categories')->updateMany(
            ['articles.ref_id' => $ref],
            ['$set' => ['articles.$[copy].title.en' => $rename['title'], 'articles.$[copy].slug.en' => $rename['slug'], 'updated_at' => $now]],
            ['arrayFilters' => [['copy.ref_id' => $ref]]],
        );
    }

    public function prepareReassign(array $move, array $current): mixed
    {
        return null;
    }

    public function reassignArticle(array $move, mixed $prepared): void
    {
        $database = $this->database();
        $ref = $this->articleIds[$move['id']];
        $from = $this->categoryIds[$move['from']];
        $to = new ObjectId($this->categoryIds[$move['to']]);
        $now = new UTCDateTime;

        $target = $database->selectCollection('categories')->findOne(['_id' => $to], ['projection' => self::MINI_CATEGORY] + self::TYPEMAP);

        // replace the link in place (keeps the order), return the fields of the MiniArticle copy
        $article = $database->selectCollection('articles')->findOneAndUpdate(
            ['_id' => new ObjectId($ref), 'categories.ref_id' => $from],
            ['$set' => ['categories.$' => self::miniCategory($target), 'updated_at' => $now]],
            ['projection' => self::MINI_ARTICLE, 'returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER] + self::TYPEMAP,
        );

        $database->selectCollection('categories')->updateOne(
            ['_id' => new ObjectId($from)],
            ['$pull' => ['articles' => ['ref_id' => $ref]], '$set' => ['updated_at' => $now]],
        );
        $database->selectCollection('categories')->updateOne(
            ['_id' => $to],
            ['$push' => ['articles' => self::miniArticle($article)], '$set' => ['updated_at' => $now]],
        );
    }

    public function importArticles(array $articles): void
    {
        $database = $this->database();
        $now = new UTCDateTime;

        $counter = $database->selectCollection('counters')->findOneAndUpdate(
            ['_id' => 'articles'],
            ['$inc' => ['seq' => count($articles)]],
            ['returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER] + self::TYPEMAP,
        );
        $first = (int) $counter['seq'] - count($articles) + 1;

        $slugs = array_values(array_unique(array_merge(...array_column($articles, 'categories'))));
        $categories = [];
        foreach ($database->selectCollection('categories')->find(
            ['_id' => ['$in' => array_map(fn (string $slug) => new ObjectId($this->categoryIds[$slug]), $slugs)]],
            ['projection' => self::MINI_CATEGORY] + self::TYPEMAP,
        ) as $category) {
            $categories[(string) $category['_id']] = $category;
        }

        $documents = [];
        $pushes = [];
        foreach (array_values($articles) as $k => $article) {
            $id = new ObjectId;
            $number = $first + $k;
            $document = self::articleDocument($id, ['id' => $number] + $article, array_map(
                fn (string $slug) => self::miniCategory($categories[$this->categoryIds[$slug]]),
                $article['categories'],
            ), $now);
            $documents[] = $document;
            foreach ($article['categories'] as $slug) {
                $pushes[$this->categoryIds[$slug]][] = self::miniArticle($document);
            }
            $this->articleIds[$number] = (string) $id;
        }
        $database->selectCollection('articles')->insertMany($documents);

        // one command: a $push of all the new copies per category
        $database->selectCollection('categories')->bulkWrite(array_map(
            fn (string $categoryId, array $copies) => ['updateOne' => [
                ['_id' => new ObjectId($categoryId)],
                ['$push' => ['articles' => ['$each' => $copies]], '$set' => ['updated_at' => $now]],
            ]],
            array_keys($pushes),
            $pushes,
        ));
    }

    public function bulkUpdateArticles(array $update): void
    {
        $database = $this->database();
        $refs = array_map(fn (int $id) => $this->articleIds[$id], $update['ids']);
        $date = new UTCDateTime(CarbonImmutable::parse($update['publication_date'], 'UTC'));
        $now = new UTCDateTime;

        $database->selectCollection('articles')->updateMany(
            ['_id' => ['$in' => array_map(fn (string $ref) => new ObjectId($ref), $refs)]],
            ['$set' => ['publication_date' => $date, 'updated_at' => $now]],
        );
        $database->selectCollection('categories')->updateMany(
            ['articles.ref_id' => ['$in' => $refs]],
            ['$set' => ['articles.$[copy].publication_date' => $date, 'updated_at' => $now]],
            ['arrayFilters' => [['copy.ref_id' => ['$in' => $refs]]]],
        );
    }

    public function renameCategory(array $rename): void
    {
        $database = $this->database();
        $ref = $this->categoryIds[$rename['slug']];
        $now = new UTCDateTime;

        // the category lists its article copies: update those articles by _id (no index on categories.ref_id)
        $category = $database->selectCollection('categories')->findOneAndUpdate(
            ['_id' => new ObjectId($ref)],
            ['$set' => ['name.en' => $rename['name'], 'description.en' => $rename['description'], 'updated_at' => $now]],
            ['projection' => ['articles.ref_id' => 1]] + self::TYPEMAP,
        );
        $articleIds = array_map(fn (array $mini) => new ObjectId($mini['ref_id']), $category['articles'] ?? []);
        $database->selectCollection('articles')->updateMany(
            ['_id' => ['$in' => $articleIds]],
            ['$set' => ['categories.$[copy].name.en' => $rename['name'], 'categories.$[copy].description.en' => $rename['description'], 'updated_at' => $now]],
            ['arrayFilters' => [['copy.ref_id' => $ref]]],
        );
    }

    public function bulkDeleteArticles(array $delete): void
    {
        $database = $this->database();
        $refs = array_map(fn (int $id) => $this->articleIds[$id], $delete['ids']);
        $ids = array_map(fn (string $ref) => new ObjectId($ref), $refs);

        $categoryIds = [];
        foreach ($database->selectCollection('articles')->find(['_id' => ['$in' => $ids]], ['projection' => ['categories.ref_id' => 1]] + self::TYPEMAP) as $article) {
            foreach ($article['categories'] as $mini) {
                $categoryIds[$mini['ref_id']] = new ObjectId($mini['ref_id']);
            }
        }
        $database->selectCollection('articles')->deleteMany(['_id' => ['$in' => $ids]]);
        $database->selectCollection('categories')->updateMany(
            ['_id' => ['$in' => array_values($categoryIds)]],
            ['$pull' => ['articles' => ['ref_id' => ['$in' => $refs]]], '$set' => ['updated_at' => new UTCDateTime]],
        );
        $database->selectCollection('comments')->deleteMany(['article_id' => ['$in' => $refs]]);
    }

    public function deleteArticle(array $delete): void
    {
        $database = $this->database();
        $ref = $this->articleIds[$delete['id']];

        $article = $database->selectCollection('articles')->findOneAndDelete(
            ['_id' => new ObjectId($ref)],
            ['projection' => ['categories.ref_id' => 1]] + self::TYPEMAP,
        );

        $database->selectCollection('categories')->updateMany(
            ['_id' => ['$in' => array_map(fn (array $mini) => new ObjectId($mini['ref_id']), $article['categories'])]],
            ['$pull' => ['articles' => ['ref_id' => $ref]], '$set' => ['updated_at' => new UTCDateTime]],
        );
        $database->selectCollection('comments')->deleteMany(['article_id' => $ref]);
    }
}
