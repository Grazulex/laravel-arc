<?php

declare(strict_types=1);

use Grazulex\LaravelArc\Generator\DtoGenerator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;

enum ArcOptionsBackedRole: string
{
    case User = 'user';
    case Editor = 'editor';
}

enum ArcOptionsIntLevel: int
{
    case Low = 1;
    case High = 2;
}

enum ArcOptionsPureStatus
{
    case Draft;
    case Published;
}

/**
 * Generates a DTO with the real `dto:generate` command from a YAML file and loads the class.
 */
function arcOptionsGenerate(string $class, string $fieldsYaml): string
{
    $dir = sys_get_temp_dir().'/arc-options-'.bin2hex(random_bytes(4));
    mkdir($dir);
    config()->set('dto.definitions_path', $dir);
    file_put_contents($dir.'/def.yaml', "header:\n  dto: {$class}\n  namespace: ArcOptionsTest\nfields:\n{$fieldsYaml}");

    $output = $dir.'/'.$class.'.php';
    expect(Artisan::call('dto:generate', ['filename' => 'def.yaml', '--output' => $output]))->toBe(0);

    require_once $output;

    return 'ArcOptionsTest\\'.$class;
}

it('keeps the enum values allow-list when generating from a YAML file', function () {
    $class = arcOptionsGenerate('ArcOptionsValuesDto', <<<'YAML'
  role:
    type: enum
    values: [user, editor]
YAML);

    expect($class::rules()['role'])->toContain('in:user,editor')
        ->and($class::passes(['role' => 'editor']))->toBeTrue()
        ->and($class::passes(['role' => 'admin']))->toBeFalse();
});

it('keeps the enum class constraint when generating from a YAML file', function () {
    $class = arcOptionsGenerate('ArcOptionsClassDto', <<<'YAML'
  role:
    type: enum
    class: ArcOptionsBackedRole
  level:
    type: enum
    enum_class: ArcOptionsIntLevel
  status:
    type: enum
    class: ArcOptionsPureStatus
YAML);

    // The generated properties are strings, so the int-backed enum is fed with numeric strings
    expect($class::passes(['role' => 'user', 'level' => '2', 'status' => 'Draft']))->toBeTrue()
        ->and($class::passes(['role' => 'editor', 'level' => '1', 'status' => 'Published']))->toBeTrue()
        ->and($class::passes(['role' => 'superuser', 'level' => '1', 'status' => 'Draft']))->toBeFalse()
        ->and($class::passes(['role' => 'user', 'level' => '9', 'status' => 'Draft']))->toBeFalse()
        ->and($class::passes(['role' => 'user', 'level' => 'High', 'status' => 'Draft']))->toBeFalse()
        ->and($class::passes(['role' => 'user', 'level' => '1', 'status' => 'Deleted']))->toBeFalse()
        ->and($class::passes(['role' => ['user'], 'level' => '1', 'status' => 'Draft']))->toBeFalse();
});

it('expands bare in_enum and enum_exists rules with the enum class', function () {
    $class = arcOptionsGenerate('ArcOptionsCustomRuleDto', <<<'YAML'
  role:
    type: enum
    class: ArcOptionsBackedRole
    rules: [in_enum]
YAML);

    $rules = $class::rules()['role'];

    expect($rules)->not->toContain('in_enum')
        ->and($rules)->toContain('in_enum:\\ArcOptionsBackedRole')
        ->and($class::passes(['role' => 'editor']))->toBeTrue()
        ->and($class::passes(['role' => 'admin']))->toBeFalse();
});

it('keeps the field transformers when generating from a YAML file', function () {
    $class = arcOptionsGenerate('ArcOptionsTransformersDto', <<<'YAML'
  email:
    type: string
    transformers: [trim, lowercase]
  secret:
    type: string
    transformers: [encrypt]
YAML);

    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

    $dto = $class::fromArray(['email' => '  Jane@Example.COM ', 'secret' => 'top-secret']);

    expect($dto->email)->toBe('jane@example.com')
        ->and($dto->secret)->not->toBe('top-secret')
        ->and(decrypt($dto->secret))->toBe('top-secret');
});

it('leaves the other fields unchanged when generating from a YAML file', function () {
    $class = arcOptionsGenerate('ArcOptionsPlainDto', <<<'YAML'
  name:
    type: string
    rules: [max:10]
  age:
    type: integer
YAML);

    expect($class::rules())->toBe([
        'name' => ['string', 'required', 'max:10'],
        'age' => ['integer', 'required'],
    ])->and($class::fromArray(['name' => ' Bob ', 'age' => 3])->name)->toBe(' Bob ');
});

it('validates the enum class rule produced by the array generation path', function () {
    $code = DtoGenerator::make()->generateFromDefinition([
        'header' => ['dto' => 'ArcOptionsArrayEnumDto', 'namespace' => 'ArcOptionsTest'],
        'fields' => ['role' => ['type' => 'enum', 'class' => 'ArcOptionsBackedRole']],
    ]);
    eval(mb_substr($code, 5));

    expect(ArcOptionsTest\ArcOptionsArrayEnumDto::passes(['role' => 'user']))->toBeTrue()
        ->and(ArcOptionsTest\ArcOptionsArrayEnumDto::passes(['role' => 'admin']))->toBeFalse();
});

it('rejects values when the enum rule names a missing class', function () {
    expect(Validator::make(['role' => 'user'], ['role' => 'enum:\\App\\Enums\\Missing'])->fails())->toBeTrue()
        ->and(Validator::make(['role' => 'user'], ['role' => 'enum'])->fails())->toBeTrue();
});
