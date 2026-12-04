<?php

declare(strict_types=1);

namespace Grazulex\LaravelArc\Support\Definition;

use DateTimeInterface;
use Grazulex\LaravelArc\Support\Traits\Behavioral\BehavioralTraitRegistry;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use Symfony\Component\Yaml\Yaml;
use Throwable;
use Traversable;
use UnitEnum;

/**
 * Builds a YAML DTO definition from an existing PHP class, using Reflection.
 *
 * Fields come from the public, non-static properties of the class (constructor parameters
 * first, in their order). Types, nullability and default values are read from the declarations,
 * array item types from the "@var" / "@param" docblocks, behavioral traits from the traits used
 * by the class, the model from a static fromModel() method and extra validation rules from a
 * public static rules() method. Anything that cannot be expressed in YAML is reported as a warning.
 */
final class ClassDefinitionExtractor
{
    /**
     * Rules that Arc derives from the field definition itself (required flag, nullability).
     *
     * @var list<string>
     */
    private const DERIVED_RULES = ['required', 'nullable', 'sometimes'];

    private const IDENTIFIER_PATTERN = '/^[A-Za-z_]\w*$/';

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, array<string, string>> */
    private array $imports = [];

    /**
     * Extract the definition of a class.
     *
     * @param  string  $class  Fully qualified class name
     * @param  string|null  $dtoName  DTO class name written in the definition (defaults to the class short name)
     * @return array{dto: string, definition: array{header: array<string, mixed>, fields: array<string, array<string, mixed>>}, warnings: list<string>}
     *
     * @throws InvalidArgumentException When the class does not exist or the DTO name is invalid
     */
    public function extract(string $class, ?string $dtoName = null): array
    {
        $this->warnings = [];
        $class = mb_ltrim(mb_trim($class), '\\');

        if ($class === '' || ! class_exists($class)) {
            throw new InvalidArgumentException("Class '{$class}' does not exist.");
        }

        $reflection = new ReflectionClass($class);

        if ($reflection->isEnum()) {
            throw new InvalidArgumentException("'{$class}' is an enum, not a DTO class.");
        }

        $dtoName ??= $reflection->getShortName();

        if (preg_match(self::IDENTIFIER_PATTERN, $dtoName) !== 1) {
            throw new InvalidArgumentException("Invalid DTO class name '{$dtoName}'.");
        }

        $traits = $this->behavioralTraits($reflection);
        $traitFields = array_keys(BehavioralTraitRegistry::getFieldsForTraits($traits));

        $header = ['dto' => $dtoName];

        if ($reflection->getNamespaceName() !== '') {
            $header['namespace'] = $reflection->getNamespaceName();
        }

        $model = $this->model($reflection);
        if ($model !== null) {
            $header['model'] = $model;
        }

        if ($traits !== []) {
            $header['traits'] = $traits;
        }

        $fields = [];
        foreach ($this->properties($reflection) as $name => [$property, $parameter]) {
            if (in_array($name, $traitFields, true)) {
                continue;
            }

            $fields[$name] = $this->field($reflection, $property, $parameter);
        }

        $fields = $this->applyRules($reflection, $fields, $traitFields);

        if ($fields === []) {
            $this->warnings[] = 'No public property was found: the definition has no fields.';
        }

        return [
            'dto' => $dtoName,
            'definition' => ['header' => $header, 'fields' => $fields],
            'warnings' => array_values(array_unique($this->warnings)),
        ];
    }

    /**
     * Render a definition as YAML, with the warnings listed in a comment at the top of the file.
     *
     * @param  array<string, mixed>  $definition
     * @param  list<string>  $warnings
     */
    public function toYaml(array $definition, string $sourceClass, array $warnings = []): string
    {
        $lines = ['# DTO definition generated from '.mb_ltrim($sourceClass, '\\').' by dto:definition-from-class'];

        if ($warnings !== []) {
            $lines[] = '#';
            $lines[] = '# Review before generating:';

            foreach ($warnings as $warning) {
                $lines[] = '#   - '.str_replace(["\r\n", "\r", "\n"], ' ', $warning);
            }
        }

        return implode("\n", $lines)."\n\n".Yaml::dump($definition, 3, 2);
    }

    private function shortName(string $class): string
    {
        $class = mb_trim($class, '\\');
        $position = mb_strrpos($class, '\\');

        return $position === false ? $class : mb_substr($class, $position + 1);
    }

    /**
     * Names of the registered behavioral traits used by the class (or its parents).
     *
     * @param  ReflectionClass<object>  $reflection
     * @return list<string>
     */
    private function behavioralTraits(ReflectionClass $reflection): array
    {
        $byClass = [];
        foreach (BehavioralTraitRegistry::getTraits() as $name => $infoClass) {
            if (! method_exists($infoClass, 'getTraitClass')) {
                continue;
            }

            $method = new ReflectionMethod($infoClass, 'getTraitClass');

            if (! $method->isPublic() || ! $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            $traitClass = $method->invoke(null);

            if (is_string($traitClass) && $traitClass !== '') {
                $byClass[mb_ltrim($traitClass, '\\')] = $name;
            }
        }

        $traits = [];
        $current = $reflection;

        do {
            foreach ($current->getTraitNames() as $traitName) {
                $name = $byClass[$traitName] ?? null;

                if ($name === null && BehavioralTraitRegistry::hasTrail($this->shortName($traitName))) {
                    $name = $this->shortName($traitName);
                }

                if ($name !== null && ! in_array($name, $traits, true)) {
                    $traits[] = $name;
                }
            }

            $current = $current->getParentClass();
        } while ($current !== false);

        return $traits;
    }

    /**
     * The model class accepted by a static fromModel() method, if any.
     *
     * @param  ReflectionClass<object>  $reflection
     */
    private function model(ReflectionClass $reflection): ?string
    {
        if (! $reflection->hasMethod('fromModel')) {
            return null;
        }

        $method = $reflection->getMethod('fromModel');
        $type = ($method->getParameters()[0] ?? null)?->getType();

        if (! $method->isStatic() || ! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        $model = mb_ltrim($type->getName(), '\\');

        return $model === Model::class ? null : $model;
    }

    /**
     * Public, non-static properties: constructor parameters first, then the other properties.
     *
     * @param  ReflectionClass<object>  $reflection
     * @return array<string, array{0: ReflectionProperty, 1: ReflectionParameter|null}>
     */
    private function properties(ReflectionClass $reflection): array
    {
        $properties = [];
        $constructor = $reflection->getConstructor();

        if ($constructor instanceof ReflectionMethod) {
            foreach ($constructor->getParameters() as $parameter) {
                $name = $parameter->getName();

                if (! $reflection->hasProperty($name)) {
                    continue;
                }

                $property = $reflection->getProperty($name);

                if ($property->isPublic() && ! $property->isStatic()) {
                    $properties[$name] = [$property, $parameter];
                }
            }
        }

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();

            if (! isset($properties[$name]) && ! $property->isStatic()) {
                $properties[$name] = [$property, null];
            }
        }

        return $properties;
    }

    /**
     * @param  ReflectionClass<object>  $owner
     * @return array<string, mixed>
     */
    private function field(ReflectionClass $owner, ReflectionProperty $property, ?ReflectionParameter $parameter): array
    {
        $name = $property->getName();
        $type = $property->getType() ?? $parameter?->getType();

        $field = $this->mapType($owner, $name, $type, $this->docType($property, $parameter));

        if (! $type instanceof ReflectionType || $type->allowsNull()) {
            $field['required'] = false;
        }

        [$hasDefault, $default] = $this->defaultValue($name, $property, $parameter);

        if ($hasDefault && $default !== null) {
            [$exportable, $value] = $this->exportDefault($field, $default);

            if ($exportable) {
                $field['default'] = $value;
            } else {
                $this->warnings[] = "Field '{$name}': its default value cannot be written in YAML and was left out.";
            }
        }

        return $field;
    }

    /**
     * @param  ReflectionClass<object>  $owner
     * @return array<string, mixed>
     */
    private function mapType(ReflectionClass $owner, string $name, ?ReflectionType $type, ?string $docType): array
    {
        if (! $type instanceof ReflectionType) {
            $this->warnings[] = "Field '{$name}': no type is declared, mapped to 'string'.";

            return ['type' => 'string'];
        }

        if (! $type instanceof ReflectionNamedType) {
            $this->warnings[] = "Field '{$name}': the type '{$type}' is not supported, mapped to 'string'.";

            return ['type' => 'string'];
        }

        $typeName = $type->getName();

        if ($type->isBuiltin()) {
            return match ($typeName) {
                'string' => ['type' => 'string'],
                'int' => ['type' => 'integer'],
                'float' => ['type' => 'float'],
                'bool', 'true', 'false' => ['type' => 'boolean'],
                'array', 'iterable' => $this->arrayField($owner, $docType),
                'object' => $this->unsupported($name, $typeName, 'json'),
                default => $this->unsupported($name, $typeName, 'string'),
            };
        }

        $parent = $owner->getParentClass();
        $typeName = match (mb_strtolower($typeName)) {
            'self', 'static' => $owner->getName(),
            'parent' => $parent !== false ? $parent->getName() : $typeName,
            default => mb_ltrim($typeName, '\\'),
        };

        return $this->classField($name, $typeName);
    }

    /**
     * @return array<string, mixed>
     */
    private function classField(string $name, string $class): array
    {
        if (enum_exists($class)) {
            return ['type' => 'enum', 'class' => $class];
        }

        if (! class_exists($class) && ! interface_exists($class)) {
            $this->warnings[] = "Field '{$name}': class '{$class}' does not exist, mapped to 'string'.";

            return ['type' => 'string'];
        }

        if (is_a($class, DateTimeInterface::class, true)) {
            return ['type' => 'datetime'];
        }

        if (is_a($class, Traversable::class, true)) {
            return $this->unsupported($name, $class, 'array');
        }

        if ((new ReflectionClass($class))->isInternal()) {
            return $this->unsupported($name, $class, 'json');
        }

        return ['type' => 'dto', 'dto' => $class];
    }

    /**
     * @return array{type: string}
     */
    private function unsupported(string $name, string $type, string $fallback): array
    {
        $this->warnings[] = "Field '{$name}': the type '{$type}' is not supported, mapped to '{$fallback}'.";

        return ['type' => $fallback];
    }

    /**
     * @param  ReflectionClass<object>  $owner
     * @return array<string, mixed>
     */
    private function arrayField(ReflectionClass $owner, ?string $docType): array
    {
        $itemType = $docType !== null ? $this->itemType($docType) : null;
        $items = $itemType !== null ? $this->itemConfig($owner, $itemType) : null;

        return $items === null ? ['type' => 'array'] : ['type' => 'array', 'items' => $items];
    }

    /**
     * The item type of a docblock array type (list<X>, array<K, X>, X[]...).
     */
    private function itemType(string $docType): ?string
    {
        $parts = array_values(array_filter(
            $this->splitTopLevel(mb_ltrim(mb_trim($docType), '?'), '|'),
            fn (string $part): bool => mb_strtolower($part) !== 'null'
        ));

        if (count($parts) !== 1) {
            return null;
        }

        $type = $parts[0];

        if (str_ends_with($type, '[]')) {
            return mb_substr($type, 0, -2);
        }

        if (preg_match('/^([\w\\\\-]+)<(.+)>$/s', $type, $matches) !== 1) {
            return null;
        }

        $base = mb_strtolower($matches[1]);
        $collections = ['array', 'list', 'iterable', 'non-empty-array', 'non-empty-list'];

        if (! in_array($base, $collections, true) && $this->shortName($base) !== 'collection') {
            return null;
        }

        $arguments = $this->splitTopLevel($matches[2], ',');

        return $arguments === [] ? null : $arguments[count($arguments) - 1];
    }

    /**
     * @param  ReflectionClass<object>  $owner
     * @return array<string, string>|null
     */
    private function itemConfig(ReflectionClass $owner, string $itemType): ?array
    {
        $scalar = match (mb_strtolower($itemType)) {
            'string', 'non-empty-string' => 'string',
            'int', 'integer', 'positive-int', 'negative-int', 'non-negative-int' => 'integer',
            'float', 'double' => 'float',
            'bool', 'boolean' => 'boolean',
            default => null,
        };

        if ($scalar !== null) {
            return ['type' => $scalar];
        }

        $class = $this->resolveClassName($owner, $itemType);

        if ($class === null) {
            return null;
        }

        if (enum_exists($class)) {
            return ['type' => 'enum', 'class' => $class];
        }

        if (is_a($class, DateTimeInterface::class, true)) {
            return ['type' => 'datetime'];
        }

        if ((new ReflectionClass($class))->isInternal()) {
            return null;
        }

        return ['type' => 'dto', 'dto' => $class];
    }

    /**
     * Resolve a class name written in a docblock, using the imports of the file declaring the class.
     *
     * @param  ReflectionClass<object>  $owner
     * @return class-string|null
     */
    private function resolveClassName(ReflectionClass $owner, string $name): ?string
    {
        if (preg_match('/^\\\\?[A-Za-z_][\w\\\\]*$/', $name) !== 1) {
            return null;
        }

        if (str_starts_with($name, '\\')) {
            $candidates = [mb_ltrim($name, '\\')];
        } else {
            $segments = explode('\\', $name);
            $alias = mb_strtolower($segments[0]);
            $imports = $this->imports($owner);
            $candidates = [];

            if (isset($imports[$alias])) {
                $segments[0] = $imports[$alias];
                $candidates[] = implode('\\', $segments);
            }

            if ($owner->getNamespaceName() !== '') {
                $candidates[] = $owner->getNamespaceName().'\\'.$name;
            }

            $candidates[] = $name;
        }

        foreach ($candidates as $candidate) {
            if (class_exists($candidate) || interface_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The "use" imports of the file declaring a class, keyed by lowercase alias.
     *
     * @param  ReflectionClass<object>  $owner
     * @return array<string, string>
     */
    private function imports(ReflectionClass $owner): array
    {
        $file = $owner->getFileName();

        if ($file === false) {
            return [];
        }

        if (isset($this->imports[$file])) {
            return $this->imports[$file];
        }

        $imports = [];
        $content = @file_get_contents($file);

        if (is_string($content) && preg_match_all('/^\s*use\s+\\\\?([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;/m', $content, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $alias = $match[2] ?? $this->shortName($match[1]);
                $imports[mb_strtolower($alias)] ??= $match[1];
            }
        }

        return $this->imports[$file] = $imports;
    }

    private function docType(ReflectionProperty $property, ?ReflectionParameter $parameter): ?string
    {
        $doc = $property->getDocComment();

        if (is_string($doc)) {
            $type = $this->tagType($doc, '@var');

            if ($type !== null) {
                return $type;
            }
        }

        if (! $parameter instanceof ReflectionParameter) {
            return null;
        }

        $doc = $parameter->getDeclaringFunction()->getDocComment();

        return is_string($doc) ? $this->tagType($doc, '@param', $parameter->getName()) : null;
    }

    /**
     * Read the type of a docblock tag, optionally the one documenting a given variable.
     */
    private function tagType(string $doc, string $tag, ?string $variable = null): ?string
    {
        $chars = mb_str_split($doc);
        $offset = 0;

        while (($position = mb_strpos($doc, $tag, $offset)) !== false) {
            $offset = $position + mb_strlen($tag);
            $index = $offset;

            if (! isset($chars[$index]) || ! $this->isSpace($chars[$index])) {
                continue;
            }

            while (isset($chars[$index]) && $this->isSpace($chars[$index])) {
                $index++;
            }

            $type = '';
            $depth = 0;

            while (isset($chars[$index]) && ($depth > 0 || ! $this->isSpace($chars[$index]))) {
                $char = $chars[$index];

                if (in_array($char, ['<', '{', '('], true)) {
                    $depth++;
                } elseif (in_array($char, ['>', '}', ')'], true)) {
                    $depth--;
                }

                $type .= $char;
                $index++;
            }

            if ($type === '' || $type === '*/') {
                continue;
            }

            if ($variable === null) {
                return $type;
            }

            $rest = mb_substr($doc, $index);

            if (preg_match('/^\s+(?:\.\.\.)?\$(\w+)/', $rest, $matches) === 1 && $matches[1] === $variable) {
                return $type;
            }
        }

        return null;
    }

    private function isSpace(string $char): bool
    {
        return in_array($char, [' ', "\t", "\n", "\r"], true);
    }

    /**
     * Split a type expression on a separator, ignoring the separators nested in <>, {} or ().
     *
     * @return list<string>
     */
    private function splitTopLevel(string $value, string $separator): array
    {
        $parts = [];
        $current = '';
        $depth = 0;

        foreach (mb_str_split($value) as $char) {
            if (in_array($char, ['<', '{', '('], true)) {
                $depth++;
            } elseif (in_array($char, ['>', '}', ')'], true)) {
                $depth--;
            }

            if ($depth === 0 && $char === $separator) {
                $parts[] = mb_trim($current);
                $current = '';

                continue;
            }

            $current .= $char;
        }

        $parts[] = mb_trim($current);

        return array_values(array_filter($parts, fn (string $part): bool => $part !== ''));
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function defaultValue(string $name, ReflectionProperty $property, ?ReflectionParameter $parameter): array
    {
        try {
            if ($parameter instanceof ReflectionParameter && $parameter->isDefaultValueAvailable()) {
                return [true, $parameter->getDefaultValue()];
            }

            if ($property->hasDefaultValue()) {
                return [true, $property->getDefaultValue()];
            }
        } catch (Throwable) {
            $this->warnings[] = "Field '{$name}': its default value could not be read and was left out.";
        }

        return [false, null];
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array{0: bool, 1: mixed}
     */
    private function exportDefault(array $field, mixed $default): array
    {
        if ($default instanceof UnitEnum) {
            if (($field['type'] ?? null) !== 'enum') {
                return [false, null];
            }

            // The generator upper-cases a bare case name: use the full reference for other spellings
            $case = $default->name;

            return [true, $case === mb_strtoupper($case) ? $case : '\\'.$default::class.'::'.$case];
        }

        return [$this->isPlainValue($default), $default];
    }

    private function isPlainValue(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! $this->isPlainValue($item)) {
                    return false;
                }
            }

            return true;
        }

        return $value === null || is_scalar($value);
    }

    /**
     * Copy the string rules returned by a public static rules() method into the fields.
     *
     * @param  ReflectionClass<object>  $reflection
     * @param  array<string, array<string, mixed>>  $fields
     * @param  list<string>  $traitFields
     * @return array<string, array<string, mixed>>
     */
    private function applyRules(ReflectionClass $reflection, array $fields, array $traitFields): array
    {
        if (! $reflection->hasMethod('rules')) {
            return $fields;
        }

        $method = $reflection->getMethod('rules');

        if (! $method->isPublic() || ! $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
            return $fields;
        }

        try {
            $rules = $method->invoke(null);
        } catch (Throwable $e) {
            $this->warnings[] = 'The rules() method could not be called ('.$e->getMessage().'): no validation rule was copied.';

            return $fields;
        }

        if (! is_array($rules)) {
            return $fields;
        }

        foreach ($rules as $field => $fieldRules) {
            $field = (string) $field;

            if (! isset($fields[$field])) {
                if (! in_array($field, $traitFields, true)) {
                    $this->warnings[] = "The rules for '{$field}' do not match any field and were left out.";
                }

                continue;
            }

            $list = $this->normalizeRules($field, $fieldRules);

            if ($list !== []) {
                $fields[$field]['rules'] = $list;
            }
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    private function normalizeRules(string $field, mixed $rules): array
    {
        if (is_string($rules)) {
            $rules = str_contains($rules, 'regex:') ? [$rules] : explode('|', $rules);
        }

        if (! is_array($rules)) {
            $this->warnings[] = "Field '{$field}': its rules cannot be written in YAML and were left out.";

            return [];
        }

        $list = [];
        foreach ($rules as $rule) {
            if (! is_string($rule)) {
                $this->warnings[] = "Field '{$field}': rule objects and closures cannot be written in YAML and were left out.";

                continue;
            }

            $rule = mb_trim($rule);

            if ($rule !== '' && ! in_array(mb_strtolower($rule), self::DERIVED_RULES, true)) {
                $list[] = $rule;
            }
        }

        return array_values(array_unique($list));
    }
}
