<?php

namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

class DropCollection extends Command {
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'drop:collection {collection_name}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Drop all elements of the collection given as input';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct() {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle(): int
    {
        $collection_name = (string) $this->argument('collection_name');

        $model = $this->getModelPathByName($collection_name);
        if ($model === null) {
            $this->error(sprintf('No model named "%s" in app/Models.', $collection_name));

            return self::FAILURE;
        }

        $rows = $model->all();
        $count = $rows->count();
        if ($count === 0) {
            $this->warn('No record found on collection '.strtolower($collection_name));

            return self::SUCCESS;
        }

        $bar = $this->output->createProgressBar($count);
        foreach ($rows as $i => $row) {
            $bar->advance();
            $this->line(' Destroy row #'.($i + 1));
            method_exists($row, 'destroyWithSync') ? $row->destroyWithSync() : $row->delete();
        }

        return self::SUCCESS;
    }

    private function getModelPathByName(string $collection_name): ?Model
    {
        $class = $this->searchOnModels(app_path('Models'), $collection_name);

        return $class !== '' && is_subclass_of($class, Model::class) ? new $class : null;
    }

    private function searchOnModels(string $path, string $collection_name): string
    {
        $out = "";

        $results = scandir($path);
        foreach ($results as $result) {
            if ($result === '.' or $result === '..') {
                continue;
            }
            $filename = $path . '/' . $result;
            if (is_dir($filename)) {
                $out = $this->searchOnModels($filename, $collection_name) ?: $out;
            } else if (strtolower(substr($result, 0, -4)) == strtolower($collection_name)) {
                return 'App\Models\\' . substr($result, 0, -4);
            }
        }

        if (strtolower($collection_name) == "user") {
            $out = 'App\User';
        }

        return $out;
    }
}
