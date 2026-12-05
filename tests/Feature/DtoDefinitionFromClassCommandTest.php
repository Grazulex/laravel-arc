<?php

declare(strict_types=1);

use Grazulex\LaravelArc\Support\Traits\Behavioral\BehavioralTraitRegistry;
use Grazulex\LaravelArc\Support\Validation\DtoDefinitionValidator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;
use Tests\Fixtures\Dtos\LegacyAddressData;
use Tests\Fixtures\Dtos\LegacyUserData;
use Tests\Fixtures\Enums\Status;
use Tests\Fixtures\LaravelData\AlbumData;
use Tests\Fixtures\LaravelData\SongData;

beforeEach(function () {
    BehavioralTraitRegistry::registerDefaults();

    $this->definitionPath = __DIR__.'/temp_from_class_definitions';

    File::deleteDirectory($this->definitionPath);

    config()->set('dto.definitions_path', $this->definitionPath);
});

afterEach(function () {
    File::deleteDirectory($this->definitionPath);
});

it('is registered as an artisan command', function () {
    expect(array_keys(Artisan::all()))->toContain('dto:definition-from-class');
});

it('writes the definition of a class in the definitions path', function () {
    $exitCode = Artisan::call('dto:definition-from-class', ['class' => LegacyUserData::class]);
    $output = Artisan::output();
    $file = $this->definitionPath.'/legacyuserdata.yaml';

    expect($exitCode)->toBe(0);
    expect($output)->toContain('DTO YAML created at: '.$file);
    expect($output)->toContain('Review the definition before generating:');
    expect($output)->toContain("Field 'reference'");

    $definition = Yaml::parseFile($file);

    expect($definition['header']['dto'])->toBe('LegacyUserData');
    expect($definition['header']['traits'])->toBe(['HasTimestamps']);
    expect($definition['fields']['status'])->toEqual(['type' => 'enum', 'class' => Status::class, 'default' => 'DRAFT']);
});

it('uses the --name and --path options', function () {
    $customPath = $this->definitionPath.'/custom';

    $exitCode = Artisan::call('dto:definition-from-class', [
        'class' => LegacyAddressData::class,
        '--name' => 'AddressDTO',
        '--path' => $customPath,
    ]);

    expect($exitCode)->toBe(0);
    expect(Yaml::parseFile($customPath.'/address.yaml')['header']['dto'])->toBe('AddressDTO');
});

it('does not overwrite an existing file without --force', function () {
    File::ensureDirectoryExists($this->definitionPath);
    File::put($this->definitionPath.'/legacyaddressdata.yaml', 'original');

    $exitCode = Artisan::call('dto:definition-from-class', ['class' => LegacyAddressData::class]);

    expect($exitCode)->toBe(1);
    expect(Artisan::output())->toContain('Use --force to overwrite');
    expect(File::get($this->definitionPath.'/legacyaddressdata.yaml'))->toBe('original');

    $exitCode = Artisan::call('dto:definition-from-class', ['class' => LegacyAddressData::class, '--force' => true]);

    expect($exitCode)->toBe(0);
    expect(File::get($this->definitionPath.'/legacyaddressdata.yaml'))->toContain('dto: LegacyAddressData');
});

it('prints the definition without writing it with --dry-run', function () {
    $exitCode = Artisan::call('dto:definition-from-class', ['class' => LegacyAddressData::class, '--dry-run' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0);
    expect($output)->toContain('dto: LegacyAddressData');
    expect($output)->toContain('street:');
    expect(File::exists($this->definitionPath))->toBeFalse();
});

it('fails for an unknown class or an invalid name', function () {
    expect(Artisan::call('dto:definition-from-class', ['class' => 'App\Missing\NopeData']))->toBe(1);
    expect(Artisan::output())->toContain("Class 'App\Missing\NopeData' does not exist.");

    expect(Artisan::call('dto:definition-from-class', ['class' => LegacyAddressData::class, '--name' => 'Bad-Name']))->toBe(1);
    expect(Artisan::output())->toContain("Invalid DTO class name 'Bad-Name'.");

    expect(File::exists($this->definitionPath))->toBeFalse();
});

it('creates a definition from a spatie/laravel-data class', function () {
    $exitCode = Artisan::call('dto:definition-from-class', ['class' => AlbumData::class]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0);
    expect($output)->toContain('#[MapInputName] attribute is not supported');

    $definition = Yaml::parseFile($this->definitionPath.'/albumdata.yaml');

    expect($definition['header']['dto'])->toBe('AlbumData');
    expect($definition['fields']['songs']['items'])->toEqual(['type' => 'dto', 'dto' => SongData::class]);
    expect($definition['fields']['year']['rules'])->toBe(['min:1900', 'max:2100']);
});

it('produces a definition that passes dto:definition-validate', function () {
    Artisan::call('dto:definition-from-class', ['class' => LegacyAddressData::class]);

    $result = (new DtoDefinitionValidator())->validateFile($this->definitionPath.'/legacyaddressdata.yaml');

    expect($result['dto'])->toBe('LegacyAddressData');
    expect($result['errors'])->toBe([]);
});
