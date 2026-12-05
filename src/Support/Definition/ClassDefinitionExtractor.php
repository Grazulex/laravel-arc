<?php

declare(strict_types=1);

namespace Grazulex\LaravelArc\Support\Definition;

use BackedEnum;
use DateTimeInterface;
use Grazulex\LaravelArc\Support\Traits\Behavioral\BehavioralTraitRegistry;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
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
 *
 * Classes built with spatie/laravel-data are understood without requiring the package: Optional and
 * Lazy union members are unwrapped, #[DataCollectionOf] gives the item type of collections and the
 * validation attributes (#[Max], #[Email], #[Rule]...) are turned into validation rules.
 */
final class ClassDefinitionExtractor
{
    /**
     * Rules that Arc derives from the field definition itself (required flag, nullability).
     *
     * @var list<string>
     */
    private const DERIVED_RULES = ['required', 'nullable', 'sometimes'];

    private const LARAVEL_DATA_NAMESPACE = 'Spatie\\LaravelData\\';

    private const LARAVEL_DATA_OPTIONAL = 'Spatie\\LaravelData\\Optional';

    private const LARAVEL_DATA_LAZY = 'Spatie\\LaravelData\\Lazy';

    private const LARAVEL_DATA_COLLECTION_OF = 'Spatie\\LaravelData\\Attributes\\DataCollectionOf';

    private const LARAVEL_DATA_RULE = 'Spatie\\LaravelData\\Attributes\\Validation\\Rule';

    private const LARAVEL_DATA_VALIDATION_NAMESPACE = 'Spatie\\LaravelData\\Attributes\\Validation\\';

    /**
     * spatie/laravel-data validation attributes (short names) and the Laravel rule they stand for.
     *
     * @var array<string, string>
     */
    private const LARAVEL_DATA_RULES = [
        'Accepted' => 'accepted',
        'AcceptedIf' => 'accepted_if',
        'ActiveUrl' => 'active_url',
        'After' => 'after',
        'AfterOrEqual' => 'after_or_equal',
        'Alpha' => 'alpha',
        'AlphaDash' => 'alpha_dash',
        'AlphaNumeric' => 'alpha_num',
        'ArrayType' => 'array',
        'Bail' => 'bail',
        'Before' => 'before',
        'BeforeOrEqual' => 'before_or_equal',
        'Between' => 'between',
        'BooleanType' => 'boolean',
        'Confirmed' => 'confirmed',
        'CurrentPassword' => 'current_password',
        'Date' => 'date',
        'DateEquals' => 'date_equals',
        'DateFormat' => 'date_format',
        'Declined' => 'declined',
        'DeclinedIf' => 'declined_if',
        'Different' => 'different',
        'Digits' => 'digits',
        'DigitsBetween' => 'digits_between',
        'Distinct' => 'distinct',
        'DoesntEndWith' => 'doesnt_end_with',
        'DoesntStartWith' => 'doesnt_start_with',
        'Email' => 'email',
        'EndsWith' => 'ends_with',
        'Filled' => 'filled',
        'GreaterThan' => 'gt',
        'GreaterThanOrEqualTo' => 'gte',
        'Image' => 'image',
        'In' => 'in',
        'InArray' => 'in_array',
        'IntegerType' => 'integer',
        'IP' => 'ip',
        'IPv4' => 'ipv4',
        'IPv6' => 'ipv6',
        'Json' => 'json',
        'LessThan' => 'lt',
        'LessThanOrEqualTo' => 'lte',
        'Lowercase' => 'lowercase',
        'MacAddress' => 'mac_address',
        'Max' => 'max',
        'MaxDigits' => 'max_digits',
        'Mimes' => 'mimes',
        'MimeTypes' => 'mimetypes',
        'Min' => 'min',
        'MinDigits' => 'min_digits',
        'MultipleOf' => 'multiple_of',
        'NotIn' => 'not_in',
        'NotRegex' => 'not_regex',
        'Nullable' => 'nullable',
        'Numeric' => 'numeric',
        'Present' => 'present',
        'Prohibited' => 'prohibited',
        'Regex' => 'regex',
        'Required' => 'required',
        'Same' => 'same',
        'Size' => 'size',
        'Sometimes' => 'sometimes',
        'StartsWith' => 'starts_with',
        'StringType' => 'string',
        'Timezone' => 'timezone',
        'Ulid' => 'ulid',
        'Uppercase' => 'uppercase',
        'Url' => 'url',
        'Uuid' => 'uuid',
    ];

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

        foreach ($reflection->getAttributes() as $attribute) {
            $attributeName = mb_ltrim($attribute->getName(), '\\');

            if (str_starts_with($attributeName, self::LARAVEL_DATA_NAMESPACE)) {
                $this->warnings[] = 'The #['.$this->shortName($attributeName).'] class attribute is not supported and was left out.';
            }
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
        $declared = $property->getType() ?? $parameter?->getType();
        [$type, $optional] = $this->unwrapLaravelDataType($name, $declared);
        $attributes = $this->attributes($property, $parameter);

        $collectionOf = $this->collectionOf($owner, $attributes);
        $docType = $this->docType($property, $parameter);
        $itemType = $collectionOf ?? ($docType !== null ? $this->itemType($docType) : null);

        $field = $this->mapType($owner, $name, $type, $itemType);

        if (! $declared instanceof ReflectionType || $declared->allowsNull() || $optional) {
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

        $rules = $this->attributeRules($name, $attributes);

        if ($rules !== []) {
            $field['rules'] = $rules;
        }

        return $field;
    }

    /**
     * Remove the spatie/laravel-data Optional and Lazy members of a union type.
     *
     * @return array{0: ReflectionType|null, 1: bool} The type to map and whether the field is optional
     */
    private function unwrapLaravelDataType(string $name, ?ReflectionType $type): array
    {
        if (! $type instanceof ReflectionUnionType) {
            return [$type, false];
        }

        $optional = false;
        $lazy = false;
        $kept = [];

        foreach ($type->getTypes() as $member) {
            if (! $member instanceof ReflectionNamedType) {
                $kept[] = $member;

                continue;
            }

            $memberName = mb_ltrim($member->getName(), '\\');

            if ($member->isBuiltin()) {
                if (mb_strtolower($memberName) !== 'null') {
                    $kept[] = $member;
                }

                continue;
            }

            if ($this->isA($memberName, self::LARAVEL_DATA_OPTIONAL)) {
                $optional = true;
            } elseif ($this->isA($memberName, self::LARAVEL_DATA_LAZY)) {
                $lazy = true;
            } else {
                $kept[] = $member;
            }
        }

        if (! $optional && ! $lazy) {
            return [$type, false];
        }

        if ($lazy) {
            $this->warnings[] = "Field '{$name}': Lazy values are not supported, the field is always loaded.";
        }

        return [count($kept) === 1 ? $kept[0] : $type, $optional];
    }

    private function isA(string $class, string $parent): bool
    {
        return mb_strtolower($class) === mb_strtolower($parent) || is_a($class, $parent, true);
    }

    /**
     * Attributes of a property, or of its constructor parameter when the property has none.
     *
     * @return array<int, ReflectionAttribute<object>>
     */
    private function attributes(ReflectionProperty $property, ?ReflectionParameter $parameter): array
    {
        $attributes = $property->getAttributes();

        if ($attributes === [] && $parameter instanceof ReflectionParameter) {
            return $parameter->getAttributes();
        }

        return $attributes;
    }

    /**
     * The item class given by a spatie/laravel-data #[DataCollectionOf] attribute, written as a docblock type.
     *
     * @param  ReflectionClass<object>  $owner
     * @param  array<int, ReflectionAttribute<object>>  $attributes
     */
    private function collectionOf(ReflectionClass $owner, array $attributes): ?string
    {
        foreach ($attributes as $attribute) {
            if (mb_ltrim($attribute->getName(), '\\') !== self::LARAVEL_DATA_COLLECTION_OF) {
                continue;
            }

            try {
                $arguments = $attribute->getArguments();
            } catch (Throwable) {
                return null;
            }

            $class = $arguments[0] ?? $arguments['class'] ?? null;

            if (! is_string($class) || $class === '') {
                return null;
            }

            $resolved = $this->resolveClassName($owner, '\\'.mb_ltrim($class, '\\'));

            return $resolved !== null ? '\\'.$resolved : null;
        }

        return null;
    }

    /**
     * Validation rules given by spatie/laravel-data validation attributes.
     * Other spatie/laravel-data attributes (mapping, casts, transformers...) are reported.
     *
     * @param  array<int, ReflectionAttribute<object>>  $attributes
     * @return list<string>
     */
    private function attributeRules(string $name, array $attributes): array
    {
        $rules = [];

        foreach ($attributes as $attribute) {
            $attributeName = mb_ltrim($attribute->getName(), '\\');

            if (! str_starts_with($attributeName, self::LARAVEL_DATA_NAMESPACE) || $attributeName === self::LARAVEL_DATA_COLLECTION_OF) {
                continue;
            }

            $shortName = $this->shortName($attributeName);

            if (! str_starts_with($attributeName, self::LARAVEL_DATA_VALIDATION_NAMESPACE)) {
                $this->warnings[] = "Field '{$name}': the #[{$shortName}] attribute is not supported and was left out.";

                continue;
            }

            try {
                $arguments = $attribute->getArguments();
            } catch (Throwable) {
                $this->warnings[] = "Field '{$name}': the arguments of #[{$shortName}] could not be read, the rule was left out.";

                continue;
            }

            if ($attributeName === self::LARAVEL_DATA_RULE) {
                foreach ($arguments as $argument) {
                    array_push($rules, ...$this->normalizeRules($name, $argument));
                }

                continue;
            }

            $keyword = self::LARAVEL_DATA_RULES[$shortName] ?? null;
            $parameters = $keyword !== null ? $this->ruleParameters($arguments) : null;

            if ($keyword === null || $parameters === null) {
                $this->warnings[] = "Field '{$name}': the #[{$shortName}] validation attribute cannot be written in YAML and was left out.";

                continue;
            }

            if (in_array($keyword, self::DERIVED_RULES, true)) {
                continue;
            }

            $rules[] = $parameters === [] ? $keyword : $keyword.':'.implode(',', $parameters);
        }

        return array_values(array_unique($rules));
    }

    /**
     * Flatten the arguments of a validation attribute into rule parameters, or null when one cannot be written.
     *
     * @param  array<int|string, mixed>  $arguments
     * @return list<string>|null
     */
    private function ruleParameters(array $arguments): ?array
    {
        $parameters = [];

        foreach ($arguments as $argument) {
            if ($argument === null) {
                continue;
            }

            if (is_array($argument)) {
                $nested = $this->ruleParameters($argument);

                if ($nested === null) {
                    return null;
                }

                array_push($parameters, ...$nested);

                continue;
            }

            if ($argument instanceof BackedEnum) {
                $argument = $argument->value;
            } elseif ($argument instanceof UnitEnum) {
                $argument = $argument->name;
            }

            if (is_bool($argument) || ! is_scalar($argument)) {
                return null;
            }

            $parameters[] = (string) $argument;
        }

        return $parameters;
    }

    /**
     * @param  ReflectionClass<object>  $owner
     * @return array<string, mixed>
     */
    private function mapType(ReflectionClass $owner, string $name, ?ReflectionType $type, ?string $itemType = null): array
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
                'array', 'iterable' => $this->arrayField($owner, $itemType),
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

        return $this->classField($owner, $name, $typeName, $itemType);
    }

    /**
     * @param  ReflectionClass<object>  $owner
     * @return array<string, mixed>
     */
    private function classField(ReflectionClass $owner, string $name, string $class, ?string $itemType): array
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
            $this->unsupported($name, $class, 'array');

            return $this->arrayField($owner, $itemType);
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
    private function arrayField(ReflectionClass $owner, ?string $itemType): array
    {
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

        // Collection, DataCollection, PaginatedDataCollection...
        if (! in_array($base, $collections, true) && ! str_ends_with($this->shortName($base), 'collection')) {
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

        if (! $method->isPublic() || ! $method->isStatic()) {
            return $fields;
        }

        if ($method->getNumberOfRequiredParameters() > 0) {
            $this->warnings[] = 'The rules() method needs arguments and was not called: no validation rule was copied from it.';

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

            $existing = $fields[$field]['rules'] ?? [];
            $list = array_values(array_unique([
                ...(is_array($existing) ? array_values($existing) : []),
                ...$this->normalizeRules($field, $fieldRules),
            ]));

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
