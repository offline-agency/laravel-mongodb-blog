<?php

namespace App\Livewire\Admin;

use App\Models\Article;
use App\Models\Category;
use Illuminate\Support\Facades\Artisan;
use Livewire\Component;

/**
 * Runs the laravel-mongo-auto-sync 4.0 maintenance commands from the admin panel.
 */
class SyncHealth extends Component
{
    /**
     * The only commands this page can run, with their fixed arguments.
     */
    private const COMMANDS = [
        'check-config' => ['mongo-sync:check-config', []],
        'analyse' => ['mongo-sync:analyse', []],
        'fix' => ['mongo-sync:analyse', ['--fix' => true]],
        'sync-articles' => ['mongo-sync:sync-collection', ['model' => Article::class]],
        'sync-categories' => ['mongo-sync:sync-collection', ['model' => Category::class]],
    ];

    public ?string $ran = null;

    public ?int $exitCode = null;

    public string $output = '';

    public function run(string $action): void
    {
        abort_unless(array_key_exists($action, self::COMMANDS), 404);

        [$command, $parameters] = self::COMMANDS[$action];

        $this->exitCode = Artisan::call($command, $parameters);
        $this->output = trim(Artisan::output());
        $this->ran = trim($command.' '.implode(' ', array_map(
            fn ($key, $value) => is_bool($value) ? $key : '"'.$value.'"',
            array_keys($parameters),
            $parameters,
        )));
    }

    public function render()
    {
        return view('livewire.admin.sync-health', [
            'backgroundSync' => (bool) config('laravel-mongo-auto-sync.use_background_sync'),
            'queueConnection' => config('laravel-mongo-auto-sync.queue_connection') ?? config('queue.default'),
            'queueName' => config('laravel-mongo-auto-sync.queue_name') ?? 'default',
        ]);
    }
}
