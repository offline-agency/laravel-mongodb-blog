<?php

namespace Database\Seeders;

use App\Services\CategoryWriter;
use App\Support\BlogImages;
use Faker\Factory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class CategoriesTableSeeder extends Seeder
{
    public const COUNT = 10;

    public function run(CategoryWriter $writer): void
    {
        $faker = Factory::create('en_US');
        $faker->seed(2026);
        $images = BlogImages::all();
        $names = [];

        while (count($names) < self::COUNT) {
            $names[Str::slug($name = ucfirst($faker->unique()->word()))] = $name;
        }

        foreach ($names as $name) {
            $writer->create([
                'name' => $name,
                'description' => $faker->paragraph(),
                'media_path' => $faker->randomElement($images),
            ]);
        }
    }
}
