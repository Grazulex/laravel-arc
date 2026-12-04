<?php

declare(strict_types=1);

namespace Grazulex\LaravelArc\Console\Commands;

use Grazulex\LaravelArc\Support\Definition\ClassDefinitionExtractor;
use Grazulex\LaravelArc\Support\DtoPaths;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class DtoDefinitionFromClassCommand extends Command
{
    protected $signature = 'dto:definition-from-class
                            {class : Fully qualified name of the existing DTO class (e.g. App\\Data\\UserData)}
                            {--name= : DTO class name written in the definition (defaults to the class short name)}
                            {--path= : Directory where the YAML file is written (overrides config)}
                            {--force : Overwrite an existing definition file}
                            {--dry-run : Output the YAML to the console instead of writing it}';

    protected $description = 'Create a YAML DTO definition from an existing PHP class';

    public function handle(): int
    {
        $class = (string) $this->argument('class');
        $nameOption = $this->option('name');
        $name = is_string($nameOption) && $nameOption !== '' ? $nameOption : null;

        $extractor = new ClassDefinitionExtractor();

        try {
            $result = $extractor->extract($class, $name);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $yaml = $extractor->toYaml($result['definition'], $class, $result['warnings']);

        if ($this->option('dry-run')) {
            $this->line(OutputFormatter::escape($yaml));
            $this->renderWarnings($result['warnings']);

            return self::SUCCESS;
        }

        $pathOption = $this->option('path');
        $basePath = mb_rtrim(is_string($pathOption) && $pathOption !== '' ? $pathOption : DtoPaths::definitionDir(), '/');

        $basename = mb_strtolower(str_replace('DTO', '', $result['dto']));
        $filename = $basePath.'/'.($basename !== '' ? $basename : mb_strtolower($result['dto'])).'.yaml';

        if (File::exists($filename) && ! $this->option('force')) {
            $this->warn("File already exists at $filename. Use --force to overwrite.");

            return self::FAILURE;
        }

        File::ensureDirectoryExists($basePath);
        File::put($filename, $yaml);

        $this->info("DTO YAML created at: $filename");
        $this->renderWarnings($result['warnings']);

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $warnings
     */
    private function renderWarnings(array $warnings): void
    {
        if ($warnings === []) {
            return;
        }

        $this->warn('Review the definition before generating:');

        foreach ($warnings as $warning) {
            $this->line('  - <comment>'.OutputFormatter::escape($warning).'</comment>');
        }
    }
}
