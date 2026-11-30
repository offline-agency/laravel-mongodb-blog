<?php

namespace App\Console\Commands;

use App\Models\Article;
use App\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;

/**
 * Prepares the demo database: indexes (migrations), then the demo data when the database is empty.
 * Safe to run on every start: an existing database keeps its data.
 */
class BlogInstall extends Command
{
    protected $signature = 'blog:install';

    protected $description = 'Create the indexes and seed the demo data when the database is empty';

    public function handle(): int
    {
        $this->call('migrate', ['--force' => true]);

        if (Article::query()->exists() || User::query()->exists()) {
            $this->info('The database already has data: nothing seeded.');
        } else {
            $this->call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]);
            $this->info('Seeded the demo data.');
        }

        $this->newLine();
        $this->line('Log in at '.rtrim((string) config('app.url'), '/').'/login with test@test.com / demo');

        return self::SUCCESS;
    }
}
