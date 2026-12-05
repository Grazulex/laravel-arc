<?php

declare(strict_types=1);

use Grazulex\LaravelArc\Support\Definition\ClassDefinitionExtractor;
use Grazulex\LaravelArc\Support\Traits\Behavioral\BehavioralTraitRegistry;
use Symfony\Component\Yaml\Yaml;
use Tests\Fixtures\LaravelData\AlbumData;
use Tests\Fixtures\LaravelData\SongData;

beforeEach(function () {
    BehavioralTraitRegistry::registerDefaults();
});

it('builds the header of a spatie/laravel-data class', function () {
    $result = (new ClassDefinitionExtractor())->extract(AlbumData::class);

    expect($result['definition']['header'])->toEqual([
        'dto' => 'AlbumData',
        'namespace' => 'Tests\Fixtures\LaravelData',
    ]);
});

it('maps a simple spatie/laravel-data class without warnings', function () {
    $result = (new ClassDefinitionExtractor())->extract(SongData::class);

    expect($result['warnings'])->toBe([]);
    expect($result['definition']['fields'])->toEqual([
        'title' => ['type' => 'string'],
        'duration' => ['type' => 'integer'],
    ]);
});

it('unwraps Optional and Lazy union members', function () {
    $fields = (new ClassDefinitionExtractor())->extract(AlbumData::class)['definition']['fields'];

    expect($fields['label'])->toEqual(['type' => 'string', 'required' => false]);
    expect($fields['contactEmail'])->toEqual(['type' => 'string', 'required' => false, 'rules' => ['email']]);
    expect($fields['highlight'])->toEqual(['type' => 'dto', 'dto' => SongData::class]);
});

it('reads the item type of data collections', function () {
    $fields = (new ClassDefinitionExtractor())->extract(AlbumData::class)['definition']['fields'];
    $songs = ['type' => 'array', 'items' => ['type' => 'dto', 'dto' => SongData::class]];

    expect($fields['songs'])->toEqual($songs);
    expect($fields['bonusTracks'])->toEqual($songs);
    expect($fields['covers'])->toEqual($songs);
});

it('turns validation attributes into rules', function () {
    $fields = (new ClassDefinitionExtractor())->extract(AlbumData::class)['definition']['fields'];

    expect($fields['title'])->toEqual(['type' => 'string', 'rules' => ['max:120']]);
    expect($fields['year'])->toEqual(['type' => 'integer', 'rules' => ['min:1900', 'max:2100']]);
    expect($fields['format']['rules'])->toBe(['in:lp,ep,single']);
    expect($fields['catalogNumber']['rules'])->toBe(['regex:/^[A-Z]{2}-\d{3}$/']);
    expect($fields['slug']['rules'])->toBe(['alpha_dash', 'max:30']);
    expect($fields['artist']['rules'])->toBe(['max:80']);
    expect($fields['parentId'])->toEqual(['type' => 'integer', 'required' => false]);
    expect($fields['releasedAt'])->toEqual(['type' => 'datetime', 'required' => false]);
});

it('reports what cannot be carried over from spatie/laravel-data', function () {
    $warnings = implode("\n", (new ClassDefinitionExtractor())->extract(AlbumData::class)['warnings']);

    expect($warnings)->toContain('The #[MapName] class attribute is not supported and was left out.');
    expect($warnings)->toContain("Field 'artist': the #[MapInputName] attribute is not supported and was left out.");
    expect($warnings)->toContain("Field 'parentId': the #[Exists] validation attribute cannot be written in YAML and was left out.");
    expect($warnings)->toContain("Field 'highlight': Lazy values are not supported, the field is always loaded.");
    expect($warnings)->toContain("Field 'songs': the type 'Spatie\LaravelData\DataCollection' is not supported, mapped to 'array'.");
    expect($warnings)->toContain('The rules() method needs arguments and was not called');
    expect($warnings)->not->toContain("Field 'label'");
    expect($warnings)->not->toContain("Field 'bonusTracks'");
});

it('renders YAML that parses back to the laravel-data definition', function () {
    $extractor = new ClassDefinitionExtractor();
    $result = $extractor->extract(AlbumData::class);

    $yaml = $extractor->toYaml($result['definition'], AlbumData::class, $result['warnings']);

    expect(Yaml::parse($yaml))->toEqual($result['definition']);
});
