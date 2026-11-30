<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Author;
use App\Models\AuthorProfile;
use App\Models\Desk;
use App\Models\Category;
use App\User;
use Database\Seeders\DatabaseSeeder;
use Tests\TestCase;

class SeedersTest extends TestCase
{
    public function test_database_seeder_creates_the_demo_data(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(1, User::count());
        $this->assertSame(10, Category::count());
        $this->assertSame(50, Article::count());
        $this->assertSame(3, Desk::count());
        $this->assertSame(7, Author::count());
        $this->assertSame(7, AuthorProfile::count());
        $this->assertSame(2, Desk::whereNotNull('head.ref_id')->count());
        $this->assertSame(7, array_sum(Desk::all()->map(fn (Desk $desk) => count($desk->getAttributes()['authors']))->all()));
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('mongo-sync:analyse'), \Illuminate\Support\Facades\Artisan::output());
    }

    public function test_seeded_user_can_be_found_by_email(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame('John', User::where('email', 'test@test.com')->first()->name);
    }
}
