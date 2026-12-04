<?php

declare(strict_types=1);

use Grazulex\LaravelArc\Support\Definition\ClassDefinitionExtractor;
use Grazulex\LaravelArc\Support\Traits\Behavioral\BehavioralTraitRegistry;
use Symfony\Component\Yaml\Yaml;
use Tests\Fixtures\Dtos\LegacyAddressData;
use Tests\Fixtures\Dtos\LegacyUserData;
use Tests\Fixtures\Enums\Priority;
use Tests\Fixtures\Enums\Status;
use Tests\Fixtures\Models\LegacyUser;

beforeEach(function () {
    BehavioralTraitRegistry::registerDefaults();
});

it('builds the header from the class', function () {
    $result = (new ClassDefinitionExtractor())->extract(LegacyUserData::class);

    expect($result['dto'])->toBe('LegacyUserData');
    expect($result['definition']['header'])->toEqual([
        'dto' => 'LegacyUserData',
        'namespace' => 'Tests\Fixtures\Dtos',
        'model' => LegacyUser::class,
        'traits' => ['HasTimestamps'],
    ]);
});

it('uses the given DTO name', function () {
    $result = (new ClassDefinitionExtractor())->extract('\\'.LegacyUserData::class, 'UserDTO');

    expect($result['dto'])->toBe('UserDTO');
    expect($result['definition']['header']['dto'])->toBe('UserDTO');
});

it('maps the public properties to fields', function () {
    $fields = (new ClassDefinitionExtractor())->extract(LegacyUserData::class)['definition']['fields'];

    expect(array_keys($fields))->toBe([
        'id', 'name', 'nickname', 'score', 'active', 'status', 'priority',
        'birthday', 'address', 'tags', 'addresses', 'reference', 'source',
    ]);

    expect($fields['id'])->toEqual(['type' => 'integer']);
    expect($fields['nickname'])->toEqual(['type' => 'string', 'required' => false]);
    expect($fields['active'])->toEqual(['type' => 'boolean', 'default' => true]);
    expect($fields['status'])->toEqual(['type' => 'enum', 'class' => Status::class, 'default' => 'DRAFT']);
    expect($fields['priority'])->toEqual(['type' => 'enum', 'class' => Priority::class, 'required' => false]);
    expect($fields['birthday'])->toEqual(['type' => 'datetime', 'required' => false]);
    expect($fields['address'])->toEqual(['type' => 'dto', 'dto' => LegacyAddressData::class, 'required' => false]);
    expect($fields['source'])->toEqual(['type' => 'string', 'default' => 'import']);
});

it('skips static, non-public and behavioral trait properties', function () {
    $fields = (new ClassDefinitionExtractor())->extract(LegacyUserData::class)['definition']['fields'];

    expect($fields)->not->toHaveKeys(['instances', 'secret', 'created_at', 'updated_at']);
});

it('reads array item types from the docblocks', function () {
    $fields = (new ClassDefinitionExtractor())->extract(LegacyUserData::class)['definition']['fields'];

    expect($fields['tags']['items'])->toEqual(['type' => 'string']);
    expect($fields['tags']['default'])->toBe([]);
    expect($fields['addresses'])->toEqual([
        'type' => 'array',
        'items' => ['type' => 'dto', 'dto' => LegacyAddressData::class],
        'default' => [],
    ]);
});

it('copies the string rules of the rules() method', function () {
    $fields = (new ClassDefinitionExtractor())->extract(LegacyUserData::class)['definition']['fields'];

    expect($fields['name'])->toEqual(['type' => 'string', 'rules' => ['string', 'min:2', 'max:100']]);
    expect($fields['score'])->toEqual(['type' => 'float', 'default' => 1.5, 'rules' => ['numeric']]);
    expect($fields['tags']['rules'])->toBe(['array', 'max:10']);
});

it('reports what cannot be expressed in YAML', function () {
    $result = (new ClassDefinitionExtractor())->extract(LegacyUserData::class);
    $warnings = implode("\n", $result['warnings']);

    expect($result['definition']['fields']['reference'])->toEqual(['type' => 'string', 'default' => 0]);
    expect($warnings)->toMatch("/Field 'reference': the type '(string\\|int|int\\|string)' is not supported, mapped to 'string'\\./");
    expect($warnings)->toContain("Field 'score': rule objects and closures cannot be written in YAML");
    expect($warnings)->toContain("The rules for 'unknown' do not match any field");
    expect($warnings)->not->toContain('created_at');
});

it('handles classes without constructor', function () {
    $result = (new ClassDefinitionExtractor())->extract(LegacyAddressData::class);

    expect($result['warnings'])->toBe([]);
    expect($result['definition'])->toEqual([
        'header' => ['dto' => 'LegacyAddressData', 'namespace' => 'Tests\Fixtures\Dtos'],
        'fields' => [
            'street' => ['type' => 'string'],
            'city' => ['type' => 'string'],
            'zip' => ['type' => 'string', 'required' => false],
        ],
    ]);
});

it('rejects unknown classes, enums and invalid DTO names', function (string $class, ?string $name, string $message) {
    expect(fn () => (new ClassDefinitionExtractor())->extract($class, $name))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'unknown class' => ['App\Missing\NopeData', null, "Class 'App\Missing\NopeData' does not exist."],
    'enum' => [Status::class, null, 'is an enum'],
    'invalid name' => [LegacyAddressData::class, 'Bad Name', "Invalid DTO class name 'Bad Name'."],
]);

it('renders YAML that parses back to the definition', function () {
    $extractor = new ClassDefinitionExtractor();
    $result = $extractor->extract(LegacyUserData::class);

    $yaml = $extractor->toYaml($result['definition'], LegacyUserData::class, $result['warnings']);

    expect($yaml)->toStartWith('# DTO definition generated from Tests\Fixtures\Dtos\LegacyUserData by dto:definition-from-class');
    expect($yaml)->toContain('# Review before generating:');
    expect($yaml)->toContain("#   - Field 'reference'");
    expect(Yaml::parse($yaml))->toEqual($result['definition']);
});
