<?php

namespace App\Console\Commands;

use App\Vault\RecipeFile\RecipeFileFormat;
use Illuminate\Console\Command;

/**
 * Write the recipe file's JSON Schema to docs/recipe-file.schema.json (MM-29).
 *
 * The schema is built from the app's own rules (RecipeFileFormat, RecipeRules),
 * and the committed file is that output exactly. Change a bound or a unit, run
 * this, and commit the file with the change; RecipeFileSchemaTest fails until
 * you do. The recipe agent (MM-32) carries a byte-for-byte copy of the file.
 */
class RecipeSchemaCommand extends Command
{
    protected $signature = 'milly:recipe-schema {--check : Only say whether the committed file is current}';

    protected $description = 'Write the recipe file JSON Schema to docs/recipe-file.schema.json';

    public function handle(): int
    {
        $path = base_path('docs/recipe-file.schema.json');
        $schema = RecipeFileFormat::schemaJson();
        $current = is_file($path) && file_get_contents($path) === $schema;

        if ($this->option('check')) {
            $current
                ? $this->info('docs/recipe-file.schema.json is current.')
                : $this->error('docs/recipe-file.schema.json is out of date. Run php artisan milly:recipe-schema and commit it.');

            return $current ? self::SUCCESS : self::FAILURE;
        }

        file_put_contents($path, $schema);

        $this->info($current
            ? 'docs/recipe-file.schema.json was already current.'
            : 'Wrote docs/recipe-file.schema.json. Commit it, and give the recipe agent (MM-32) the same copy.');

        return self::SUCCESS;
    }
}
