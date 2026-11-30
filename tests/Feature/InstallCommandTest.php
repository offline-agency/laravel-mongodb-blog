<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Author;
use App\User;
use Tests\TestCase;

/**
 * php artisan blog:install: what the Docker container runs on every start.
 */
class InstallCommandTest extends TestCase
{
    public function test_it_creates_the_indexes_and_seeds_an_empty_database(): void
    {
        $this->artisan('blog:install')
            ->expectsOutputToContain('Seeded the demo data')
            ->expectsOutputToContain('test@test.com')
            ->assertSuccessful();

        $this->assertSame(50, Article::count());
        $this->assertSame(7, Author::count());
        $this->assertSame(1, User::count());
    }

    public function test_running_it_again_keeps_the_existing_data(): void
    {
        $this->artisan('blog:install')->assertSuccessful();
        $first = Article::orderBy('autoincrement_id')->first();

        $this->artisan('blog:install')
            ->expectsOutputToContain('already has data')
            ->assertSuccessful();

        $this->assertSame(50, Article::count());
        $this->assertSame((string) $first->id, (string) Article::orderBy('autoincrement_id')->first()->id);
    }
}
