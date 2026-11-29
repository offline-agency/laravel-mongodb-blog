<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Services\ArticleWriter;
use App\Support\BlogImages;
use Carbon\CarbonImmutable;
use Faker\Factory;
use Illuminate\Database\Seeder;

class ArticlesTableSeeder extends Seeder
{
    public const COUNT = 50;

    public function run(ArticleWriter $writer): void
    {
        $faker = Factory::create('en_US');
        $faker->seed(2027);

        $images = BlogImages::all();
        $authors = array_map(fn () => $faker->name(), range(1, 10));
        $categoryIds = Category::orderBy('name.'.cl())->get()->map(fn (Category $category) => (string) $category->getKey())->all();
        $now = CarbonImmutable::now('UTC')->startOfHour();

        for ($i = 0; $i < self::COUNT; $i++) {
            $article = $writer->create([
                'title' => rtrim($faker->sentence(), '.'),
                'excerpt' => $faker->paragraph(),
                'content' => $faker->realText(2000),
                'author' => $faker->randomElement($authors),
                'media_path' => $faker->randomElement($images),
                'publication_date' => $now->subMinutes($faker->numberBetween(0, 100 * 24 * 60))->toDateTimeString(),
                'category_ids' => $faker->randomElements($categoryIds, $faker->numberBetween(2, 4)),
            ]);

            // a few reader comments: a HasMany referenced relationship written through AutoSync
            for ($c = $faker->numberBetween(0, 2); $c > 0; $c--) {
                $article = $writer->addComment($article, $faker->firstName(), $faker->sentence(12));
            }
        }
    }
}
