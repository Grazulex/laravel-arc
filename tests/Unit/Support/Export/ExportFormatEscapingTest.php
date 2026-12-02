<?php

declare(strict_types=1);

use Grazulex\LaravelArc\Support\Export\Exporters\TomlExporter;
use Grazulex\LaravelArc\Support\Export\Exporters\XmlExporter;
use Grazulex\LaravelArc\Support\Traits\ConvertsData;
use Grazulex\LaravelArc\Support\Traits\DtoUtilities;
use Symfony\Component\Yaml\Yaml;

final class ExportEscapingTestDto
{
    use ConvertsData;
    use DtoUtilities;

    public function __construct(public readonly string $name, public readonly array $tags = []) {}

    public static function fromModel(array $model): self
    {
        return new self($model['name'], $model['tags']);
    }

    public function toArray(): array
    {
        return ['name' => $this->name, 'tags' => $this->tags];
    }
}

const EXPORT_ESCAPING_XML_KEY = 'x/><is_admin>true</is_admin><y';

it('keeps array keys from injecting XML elements', function () {
    $dto = new ExportEscapingTestDto('bob', [EXPORT_ESCAPING_XML_KEY => [], 'a b' => 'c', 'ok' => '<v>&']);

    foreach ([$dto->toXml(), (new XmlExporter())->export($dto->toArray())] as $xml) {
        $doc = simplexml_load_string($xml);

        expect($doc)->not->toBeFalse()
            ->and(isset($doc->tags->is_admin))->toBeFalse()
            ->and((string) $doc->tags->item[0]['key'])->toBe(EXPORT_ESCAPING_XML_KEY)
            ->and((string) $doc->tags->item[1]['key'])->toBe('a b')
            ->and((string) $doc->tags->item[1])->toBe('c')
            ->and((string) $doc->tags->ok)->toBe('<v>&')
            ->and((string) $doc->name)->toBe('bob');
    }
});

it('keeps array keys from injecting XML elements in collection exports', function () {
    $models = [['name' => 'bob', 'tags' => [EXPORT_ESCAPING_XML_KEY => []]]];

    $xml = ExportEscapingTestDto::collectionToXml($models);
    $doc = simplexml_load_string($xml);

    expect(isset($doc->item->tags->is_admin))->toBeFalse()
        ->and((string) $doc->item->tags->item['key'])->toBe(EXPORT_ESCAPING_XML_KEY);

    $exported = (new XmlExporter())->exportCollection([(new ExportEscapingTestDto('bob', [EXPORT_ESCAPING_XML_KEY => []]))->toArray()]);
    expect(isset(simplexml_load_string($exported)->item->tags->is_admin))->toBeFalse();
});

it('exports list arrays as item elements', function () {
    $dto = new ExportEscapingTestDto('bob', ['php', 'laravel']);

    $expected = '<tags><item>php</item><item>laravel</item></tags>';

    expect($dto->toXml())->toContain($expected)
        ->and((new XmlExporter())->export($dto->toArray()))->toContain($expected);
});

it('keeps values and keys from injecting entries in the YAML fallback', function () {
    if (function_exists('yaml_emit')) {
        $this->markTestSkipped('The fallback is only used without the yaml extension.');
    }

    $tags = ["role: admin\nx" => 'user', 'quote"key' => "multi\nline \"value\" \\ end"];
    $dto = new ExportEscapingTestDto("bob\"\nis_admin: true\nx: \"", $tags);

    $parsed = Yaml::parse($dto->toYaml());
    expect($parsed)->toBe(['name' => $dto->name, 'tags' => $tags]);

    $collection = Yaml::parse(ExportEscapingTestDto::collectionToYaml([['name' => $dto->name, 'tags' => $tags]]));
    expect($collection)->toBe(['data' => [['name' => $dto->name, 'tags' => $tags]]]);
});

it('keeps the plain YAML fallback output for simple values', function () {
    if (function_exists('yaml_emit')) {
        $this->markTestSkipped('The fallback is only used without the yaml extension.');
    }

    expect((new ExportEscapingTestDto('John Doe', ['first']))->toYaml())
        ->toBe("name: \"John Doe\"\ntags:\n  0: \"first\"\n");
});

it('keeps keys and values from injecting TOML entries', function () {
    $dto = new ExportEscapingTestDto("bob\"\nis_admin = true", ["role = \"admin\"\n#" => 'user', 'plain_key' => "it's"]);

    $toml = $dto->toToml();

    expect($toml)->not->toContain("\nis_admin = true")
        ->and($toml)->not->toContain("\nrole = \"admin\"\n")
        ->and($toml)->toContain('name = "bob\"\nis_admin = true"')
        ->and($toml)->toContain('"role = \"admin\"\n#" = "user"')
        ->and($toml)->toContain("plain_key = \"it's\"");
});

it('quotes non bare keys in the TOML exporter', function () {
    $toml = (new TomlExporter())->export(["a b\nc = 1" => 'x', 'name' => "line\nbreak"]);

    expect($toml)->toBe("\"a b\\nc = 1\" = \"x\"\nname = \"line\\nbreak\"\n");
});
