<?php

namespace Tests\Feature;

use App\Models\Category;
use Tests\Concerns\SeedsBlog;
use Tests\TestCase;

class DropCollectionCommandTest extends TestCase
{
    use SeedsBlog;

    public function test_it_destroys_every_row_of_the_collection(): void
    {
        $this->seedCategory('Travel');
        $this->seedCategory('Food');

        $this->artisan('drop:collection', ['collection_name' => 'category'])->assertSuccessful();

        $this->assertSame(0, Category::count());
    }

    public function test_it_warns_when_the_collection_is_empty(): void
    {
        $this->artisan('drop:collection', ['collection_name' => 'category'])
            ->expectsOutputToContain('No record found on collection category')
            ->assertSuccessful();
    }

    public function test_an_unknown_model_is_reported_and_nothing_is_deleted(): void
    {
        $this->seedCategory('Travel');

        $this->artisan('drop:collection', ['collection_name' => 'nope'])
            ->expectsOutputToContain('No model named "nope"')
            ->assertFailed();

        $this->assertSame(1, Category::count());
    }

    public function test_user_resolves_to_the_user_model(): void
    {
        $this->seedUser();

        $this->artisan('drop:collection', ['collection_name' => 'User'])->assertSuccessful();

        $this->assertSame(0, \App\User::count());
    }
}
