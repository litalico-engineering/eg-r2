<?php

declare(strict_types=1);

namespace Litalico\EgR2\Services;

use BackedEnum;
use DateTimeImmutable;
use Litalico\EgR2\Exceptions\InvalidOpenApiDefinitionException;
use OpenApi\Annotations\OpenApi;
use OpenApi\Annotations\Property;
use OpenApi\Annotations\Schema;
use OpenApi\Context;
use OpenApi\Generator;
use OpenApi\OpenApiException;
use Random\Randomizer;
use stdClass;
use UnitEnum;
use function abs;
use function array_diff_key;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_pop;
use function array_replace;
use function array_slice;
use function array_values;
use function basename;
use function bin2hex;
use function ceil;
use function chr;
use function class_exists;
use function config;
use function count;
use function filter_var;
use function floor;
use function in_array;
use function is_a;
use function is_array;
use function is_bool;
use function is_callable;
use function is_float;
use function is_int;
use function is_string;
use function ltrim;
use function max;
use function mb_strlen;
use function min;
use function ord;
use function preg_match;
use function preg_match_all;
use function range;
use function round;
use function rtrim;
use function serialize;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Generates random response examples from OpenAPI schemas in a scanned document.
 *
 * @package Litalico\EgR2\Services
 */
final class ResponseExampleGenerator
{
    private const MAX_EXAMPLE_LENGTH = 65_536;
    private const MAX_EXAMPLE_ITEMS = 10_000;
    private const DEFAULT_ITEMS_SPAN = 2;
    private const DEFAULT_LENGTH_SPAN = 8;
    private const DEFAULT_NUMBER_SPAN = 1000;
    private const ALPHANUMERIC = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    /** @var array<string, mixed> */
    private readonly array $rules;

    /** @var list<string> refs on the current generation path, for cycle detection */
    private array $refStack = [];

    /**
     * @param OpenApi $openApi Scanned document used to resolve `$ref` values.
     * @param array<string, mixed>|null $rules Custom generation rules; defaults to `eg_r2.response_example.rules`.
     *                                         Keys: `property:<name>`, `format:<format>`, `type:<type>`.
     *                                         Values: a fixed value, a non-string callable `fn(Schema $schema, string $path): mixed`, or the class name of an invokable.
     */
    public function __construct(
        private readonly OpenApi $openApi,
        ?array $rules = null,
        private readonly Randomizer $randomizer = new Randomizer(),
    ) {
        /** @var array<string, mixed> $configured */
        $configured = $rules ?? config('eg_r2.response_example.rules', []);
        $this->rules = $configured;
    }

    /**
     * Generates an example for the component schema declared on the given class.
     *
     * @param class-string $class
     */
    public function generateForClass(string $class, ?string $schemaName = null): mixed
    {
        $class = ltrim($class, '\\');
        $schemas = $this->isDefined($this->openApi->components) && $this->isDefined($this->openApi->components->schemas)
            ? $this->openApi->components->schemas
            : [];
        $match = null;
        foreach ($schemas as $schema) {
            /** @var Context|null $context `_context` is nullable on swagger-php 4/5 and non-nullable on 6. */
            $context = $schema->_context;
            $name = $context?->fullyQualifiedName($context->class ?? $context->enum ?? $context->interface ?? $context->trait);
            if (ltrim((string) $name, '\\') !== $class || ($schemaName !== null && $schema->schema !== $schemaName)) {
                continue;
            }
            if ($match !== null) {
                $this->invalid('$', sprintf('Multiple schemas declared on "%s". Specify a schema name.', $class));
            }
            $match = $schema;
        }
        if ($match !== null) {
            return $this->generate($match);
        }
        if ($schemaName !== null) {
            $this->invalid('$', sprintf('Schema "%s" is not declared on "%s".', $schemaName, $class));
        }

        throw new InvalidOpenApiDefinitionException([sprintf('$: No component schema is declared on class "%s".', $class)]);
    }

    public function generate(Schema $schema): mixed
    {
        $this->refStack = [];

        return $this->value($schema, '$');
    }

    private function value(Schema $schema, string $path): mixed
    {
        if ($this->isDefined($schema->example)) {
            return $schema->example;
        }

        $rule = $this->rule($schema);
        if ($rule !== null) {
            return $this->applyRule($this->rules[$rule], $schema, $path);
        }

        if ($this->hasDirectEnum($schema)) {
            $values = $this->enumValues($schema->enum, $path);

            return $values[$this->randomizer->getInt(0, count($values) - 1)];
        }

        if ($this->useDefault($schema)) {
            return $schema->default;
        }

        if ($this->isNullable($schema) && $this->repeatsReference($schema)) {
            return null;
        }
        if ($this->isDefined($schema->ref)) {
            return $this->reference($schema, $path);
        }

        if ($this->isDefined($schema->allOf)) {
            return $this->allOf($schema, $path);
        }

        foreach (['oneOf', 'anyOf'] as $composition) {
            if ($this->isDefined($schema->{$composition})) {
                return $this->choice($schema, $composition, $path);
            }
        }

        $type = $this->resolveType($schema);

        return match ($type) {
            '' => new stdClass(),
            'object' => $this->objectValue($this->properties($schema, $path)),
            'array' => $this->arrayValue($schema, $path),
            'string' => $this->stringValue($schema, $path),
            'integer', 'number' => $this->number($schema, $path),
            'boolean' => $this->randomizer->getInt(0, 1) === 1,
            'null' => null,
            default => $this->invalid($path, sprintf('Cannot generate an example for OpenAPI type "%s".', $type)),
        };
    }

    /** @param 'oneOf'|'anyOf' $composition */
    private function choice(Schema $schema, string $composition, string $path): mixed
    {
        /** @var list<Schema> $branches */
        $branches = array_values($schema->{$composition});
        if ($branches === []) {
            $this->invalid($path, sprintf('%s must contain at least one schema.', $composition));
        }
        $available = array_filter($branches, fn (Schema $branch): bool => !$this->repeatsReference($branch, $path));
        $index = $this->randomizer->pickArrayKeys($available === [] ? $branches : $available, 1)[0];

        $branch = $branches[$index];
        $value = $this->value($branch, sprintf('%s.%s[%d]', $path, $composition, $index));
        if ($value === null || (!$this->isDefined($schema->properties) && !$this->isDefined($schema->discriminator))) {
            return $value;
        }
        if (!$value instanceof stdClass && (!is_array($value) || array_is_list($value))) {
            $this->invalid($path, sprintf('%s branch must generate an object.', $composition));
        }

        $fields = $this->properties($schema, $path, (array) $value, $branch);
        if ($this->isDefined($schema->discriminator) && $this->isDefined($branch->ref)) {
            $this->applyDiscriminator($schema, $branch, $fields, $path);
        }

        return $this->objectValue($fields);
    }

    /** @param array<mixed> $fields */
    private function applyDiscriminator(Schema $schema, Schema $branch, array &$fields, string $path): void
    {
        $name = $schema->discriminator->propertyName;
        $ref = $branch->ref;
        if (!$this->isDefined($name) || !$this->isDefined($ref) || !is_string($ref)) {
            $this->invalid($path, 'Discriminator requires a property name and a referenced branch.');
        }
        $target = $this->target($ref, $path);
        $tag = basename($ref);
        $mapping = $schema->discriminator->mapping;
        if ($this->isDefined($mapping)) {
            foreach ($mapping as $key => $destination) {
                if ($destination !== $ref && $destination !== $tag) {
                    continue;
                }
                $tag = (string) $key;

                break;
            }
        }

        foreach ([$schema, $target] as $source) {
            if (!$this->isDefined($source->properties)) {
                continue;
            }
            foreach ($source->properties as $property) {
                if ($property->property !== $name) {
                    continue;
                }
                if ($this->writeOnly($property, $path)) {
                    $this->invalid($path, 'Discriminator cannot be writeOnly.');
                }
                if ($this->isDefined($property->example) || $this->rule($property) !== null || $this->isDefined($property->default)) {
                    return;
                }
                if ($this->isDefined($property->enum) && !in_array($tag, $this->enumValues($property->enum, $path), true)) {
                    $this->invalid($path, 'Discriminator does not match the property enum.');
                }
            }
        }
        $fields[$name] = $tag;
    }

    /** @param array<string, true> $seen */
    private function repeatsReference(Schema $schema, ?string $path = null, array $seen = []): bool
    {
        if ($this->refStack === [] || $this->isDefined($schema->example) || $this->rule($schema) !== null || $schema->writeOnly === true) {
            return false;
        }
        $ref = $schema->ref;
        if (is_string($ref) && $this->isDefined($ref)) {
            if (in_array($ref, $this->refStack, true)) {
                return true;
            }
            if ($path === null || array_key_exists($ref, $seen)) {
                return false;
            }
            $seen[$ref] = true;

            return $this->repeatsReference($this->target($ref, $path), $path, $seen);
        }
        $keys = ['allOf', 'oneOf', 'anyOf'];
        if ($path !== null) {
            $keys[] = 'properties';
        }
        foreach ($keys as $key) {
            if (!$this->isDefined($schema->{$key})) {
                continue;
            }
            foreach ($schema->{$key} as $branch) {
                if ($this->repeatsReference($branch, $path, $seen)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function rule(Schema $schema): ?string
    {
        if ($this->rules === []) {
            return null;
        }

        $candidates = [];
        if ($schema instanceof Property && $this->isDefined($schema->property)) {
            $candidates[] = 'property:' . $schema->property;
        }
        if ($this->isDefined($schema->format)) {
            $candidates[] = 'format:' . $schema->format;
        }
        $type = $this->resolveType($schema);
        if ($type !== '') {
            $candidates[] = 'type:' . $type;
        }

        foreach ($candidates as $candidate) {
            if (array_key_exists($candidate, $this->rules)) {
                return $candidate;
            }
        }

        return null;
    }

    private function applyRule(mixed $rule, Schema $schema, string $path): mixed
    {
        if (is_string($rule) && class_exists($rule)) {
            $rule = new $rule();
            if (!is_callable($rule)) {
                $this->invalid($path, sprintf('Rule class "%s" is not invokable.', $rule::class));
            }
        }

        // A callable string ('date', 'time', ...) is a fixed value: rules such as 'format:date' => 'date' must not call date().
        return !is_string($rule) && is_callable($rule) ? $rule($schema, $path) : $rule;
    }

    private function reference(Schema $schema, string $path): mixed
    {
        $ref = $schema->ref;
        if (!is_string($ref)) {
            $this->invalid($path, '$ref must be a string.');
        }
        if (in_array($ref, $this->refStack, true)) {
            $this->invalid($path, sprintf('Recursive $ref "%s" cannot be resolved without a nullable or empty-array escape.', $ref));
        }

        $target = $this->target($ref, $path);
        $this->refStack[] = $ref;
        $value = $this->value($target, $path);
        array_pop($this->refStack);

        return $value;
    }

    private function target(string $ref, string $path): Schema
    {
        try {
            $target = $this->openApi->ref($ref);
        } catch (OpenApiException $exception) {
            $this->invalid($path, $exception->getMessage());
        }
        if (!$target instanceof Schema) {
            $this->invalid($path, sprintf('$ref "%s" does not resolve to a schema.', $ref));
        }

        return $target;
    }

    /**
     * @param array<string, true> $seen
     * @return list<Schema>
     */
    private function intersectionParts(Schema $schema, string $path, array $seen = []): array
    {
        $parts = [$schema];
        if (is_string($schema->ref) && $this->isDefined($schema->ref)) {
            if (array_key_exists($schema->ref, $seen)) {
                $this->invalid($path, 'Recursive $ref in allOf.');
            }
            $seen[$schema->ref] = true;
            $parts = [...$parts, ...$this->intersectionParts($this->target($schema->ref, $path), $path, $seen)];
        }
        if ($this->isDefined($schema->allOf)) {
            foreach ($schema->allOf as $branch) {
                $parts = [...$parts, ...$this->intersectionParts($branch, $path, $seen)];
            }
        }

        return $parts;
    }

    private function scalarSchema(Schema $schema, string $path): ?Schema
    {
        $type = '';
        $parts = $this->intersectionParts($schema, $path);
        foreach ($parts as $part) {
            $branchType = $this->resolveType($part);
            if ($branchType === '') {
                continue;
            }
            if (in_array($type, ['integer', 'number'], true) && in_array($branchType, ['integer', 'number'], true)) {
                $type = $type === 'integer' ? $type : $branchType;

                continue;
            }
            if ($type !== '' && $type !== $branchType) {
                $this->invalid($path, 'Incompatible allOf types.');
            }
            $type = $branchType;
        }
        if ($type === '' && !array_filter($parts, fn (Schema $part): bool => $this->isDefined($part->enum))) {
            return null;
        }
        if (!in_array($type, ['object', 'array'], true)) {
            return $this->scalarIntersection($type, $parts, $path);
        }

        return null;
    }

    private function hasDirectEnum(Schema $schema): bool
    {
        return $this->isDefined($schema->enum) && !$this->isDefined($schema->allOf);
    }

    private function useDefault(Schema $schema): bool
    {
        return $this->isDefined($schema->default) && !$this->isDefined($schema->enum);
    }

    private function allOf(Schema $schema, string $path): mixed
    {
        $scalar = $this->scalarSchema($schema, $path);
        if ($scalar !== null) {
            return $this->value($scalar, $path);
        }

        $merged = [];
        foreach (array_values($schema->allOf) as $index => $branch) {
            $value = $this->value($branch, sprintf('%s.allOf[%d]', $path, $index));
            if (!$value instanceof stdClass && (!is_array($value) || array_is_list($value))) {
                $this->invalid($path, 'allOf branches must generate objects.');
            }
            $merged = array_replace($merged, (array) $value);
        }

        return $this->objectValue(array_replace($merged, $this->properties($schema, $path)));
    }

    /**
     * @param list<Schema> $parts
     */
    private function scalarIntersection(string $type, array $parts, string $path): Schema
    {
        $constraints = ['type' => $type];
        $enums = [];
        foreach ($parts as $part) {
            if ($this->isDefined($part->enum)) {
                $enums[] = $part->enum;
            }
            foreach (['minimum', 'maximum', 'minLength', 'maxLength', 'format', 'pattern', 'example', 'default', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf'] as $key) {
                if (!$this->isDefined($part->{$key})) {
                    continue;
                }
                $value = $part->{$key};
                if (($key === 'exclusiveMinimum' || $key === 'exclusiveMaximum') && is_bool($value)) {
                    if (!$value) {
                        continue;
                    }
                    $value = $key === 'exclusiveMinimum' ? $part->minimum : $part->maximum;
                    if (!$this->isDefined($value)) {
                        $this->invalid($path, 'Exclusive bound requires a matching numeric bound.');
                    }
                }
                if (!array_key_exists($key, $constraints)) {
                    $constraints[$key] = $value;

                    continue;
                }
                if ($constraints[$key] !== $value) {
                    $constraints[$key] = match ($key) {
                        'minimum', 'minLength', 'exclusiveMinimum' => max($constraints[$key], $value),
                        'maximum', 'maxLength', 'exclusiveMaximum' => min($constraints[$key], $value),
                        default => $this->invalid($path, sprintf('Conflicting allOf constraint "%s".', $key)),
                    };
                }
            }
        }

        $scalar = new Schema($constraints);
        if ($enums === [] || $this->isDefined($scalar->example) || $this->rule($scalar) !== null) {
            return $scalar;
        }

        $constraints['enum'] = $this->eligibleValues($scalar, $enums, $path);

        return new Schema($constraints);
    }

    /**
     * @param non-empty-list<mixed> $enums
     * @return list<mixed>
     */
    private function eligibleValues(Schema $scalar, array $enums, string $path): array
    {
        $domain = null;
        foreach ($enums as $enum) {
            $eligible = [];
            foreach ($this->enumValues($enum, $path) as $value) {
                // JSON treats 4 and 4.0 as equal, but never equates them with "4" or true.
                $key = $value;
                if (is_float($value) && floor($value) === $value && $value >= PHP_INT_MIN && $value < PHP_INT_MAX) {
                    $key = (int) $value;
                }
                $value = $scalar->type === 'integer' ? $key : $value;
                $index = serialize($key);
                if (($domain === null || array_key_exists($index, $domain)) && $this->matchesScalar($scalar, $value)) {
                    $eligible[$index] = $value;
                }
            }
            if ($eligible === []) {
                $this->invalid($path, 'No enum value satisfies the scalar constraints.');
            }
            $domain = $eligible;
        }

        return array_values($domain);
    }

    private function matchesScalar(Schema $schema, mixed $value): bool
    {
        $type = $schema->type;
        if (is_string($value)) {
            $length = mb_strlen($value, 'UTF-8');

            return ($type === '' || $type === 'string')
                && (!$this->isDefined($schema->minLength) || $length >= $schema->minLength)
                && (!$this->isDefined($schema->maxLength) || $length <= $schema->maxLength)
                && (!$this->isDefined($schema->pattern) || $this->matchesPattern($value, $schema->pattern))
                && (!$this->isDefined($schema->format) || $this->validFormat($value, $schema->format));
        }
        if (!is_int($value) && !is_float($value)) {
            return $type === '' || ($type === 'boolean' && is_bool($value)) || ($type === 'null' && $value === null);
        }

        return ($type === '' || $type === 'number' || ($type === 'integer' && is_int($value)))
            && $this->matchesNumber($schema, $value);
    }

    private function matchesNumber(Schema $schema, int|float $value): bool
    {
        if ($this->isDefined($schema->multipleOf) && !$this->isMultiple($value, $schema->multipleOf)) {
            return false;
        }

        return (!$this->isDefined($schema->minimum) || $value >= $schema->minimum)
            && (!$this->isDefined($schema->maximum) || $value <= $schema->maximum)
            && (!$this->isDefined($schema->exclusiveMinimum) || $value > $schema->exclusiveMinimum)
            && (!$this->isDefined($schema->exclusiveMaximum) || $value < $schema->exclusiveMaximum);
    }

    private function isMultiple(int|float $value, int|float $step): bool
    {
        if ($step <= 0) {
            return false;
        }
        if (is_int($value) && is_int($step)) {
            return $value % $step === 0;
        }
        $ratio = $value / $step;

        return abs($ratio - round($ratio)) <= PHP_FLOAT_EPSILON * abs($ratio);
    }

    /**
     * @param array<mixed> $properties
     * @return array<mixed>|stdClass
     */
    private function objectValue(array $properties): array|stdClass
    {
        return array_is_list($properties) ? (object) $properties : $properties;
    }

    /** @param array<string, true> $seen */
    private function writeOnly(Schema $property, string $path, array $seen = []): bool
    {
        if ($property->writeOnly === true) {
            return true;
        }
        if ($this->isDefined($property->allOf)) {
            foreach ($property->allOf as $branch) {
                if ($this->writeOnly($branch, $path, $seen)) {
                    return true;
                }
            }
        }
        $ref = $property->ref;
        if (!$this->isDefined($ref) || !is_string($ref) || array_key_exists($ref, $seen)) {
            return false;
        }
        $seen[$ref] = true;

        try {
            $target = $this->target($ref, $path);
        } catch (InvalidOpenApiDefinitionException) {
            // value() reports unresolved references unless an explicit override supplies the value.
            return false;
        }

        return $this->writeOnly($target, $path, $seen);
    }

    /** @return array<string|int, Property> */
    private function branchProperties(?Schema $branch, string $path): array
    {
        if ($branch === null || $this->isDefined($branch->example) || $this->rule($branch) !== null) {
            return [];
        }
        $selected = [];
        foreach ($this->intersectionParts($branch, $path) as $part) {
            if (!$this->isDefined($part->properties)) {
                continue;
            }
            foreach ($part->properties as $field) {
                $selected[$field->property] = $field;
            }
        }

        return $selected;
    }

    /**
     * @param array<mixed> $example
     * @return array<mixed>
     */
    private function properties(Schema $schema, string $path, array $example = [], ?Schema $branch = null): array
    {
        if (!$this->isDefined($schema->properties)) {
            return $example;
        }

        $selected = $this->branchProperties($branch, $path);
        foreach ($schema->properties as $property) {
            if (!$this->isDefined($property->property) || $property->property === '') {
                $this->invalid($path, 'Object properties must define a property name.');
            }
            $name = $property->property;
            $fieldPath = $path . '.' . $name;
            $field = $selected[$name] ?? null;
            if ($this->writeOnly($property, $fieldPath) || ($field !== null && $this->writeOnly($field, $fieldPath))) {
                unset($example[$name]);

                continue;
            }
            if (!array_key_exists($name, $example) || $this->isDefined($property->example)) {
                $example[$name] = $this->value($property, $fieldPath);

                continue;
            }
            if ($field === null || $this->isDefined($field->example) || $this->rule($field) !== null || $this->useDefault($field)) {
                continue;
            }
            if ($this->rule($property) !== null || $this->useDefault($property)) {
                $example[$name] = $this->value($property, $fieldPath);

                continue;
            }
            $scalar = $this->scalarSchema(new Schema(['allOf' => [$field, $property]]), $fieldPath);
            if ($scalar !== null) {
                $example[$name] = $this->value($scalar, $fieldPath);
            }
        }

        return $example;
    }

    private function resolveType(Schema $schema): string
    {
        if ($this->isDefined($schema->type)) {
            if (is_array($schema->type)) {
                foreach ($schema->type as $type) {
                    if ($type !== 'null') {
                        return (string) $type;
                    }
                }

                return 'null';
            }

            return (string) $schema->type;
        }
        if ($this->isDefined($schema->properties)) {
            return 'object';
        }
        if ($this->isDefined($schema->items)) {
            return 'array';
        }

        return '';
    }

    private function isNullable(Schema $schema): bool
    {
        if ($this->isDefined($schema->nullable) && $schema->nullable === true) {
            return true;
        }

        return $this->isDefined($schema->type) && is_array($schema->type) && in_array('null', $schema->type, true);
    }

    /**
     * @return list<mixed>
     */
    private function arrayValue(Schema $schema, string $path): array
    {
        $minimum = $this->isDefined($schema->minItems) ? max(0, (int) $schema->minItems) : null;
        $maximum = $this->isDefined($schema->maxItems) ? max(0, (int) $schema->maxItems) : null;
        if ($minimum !== null && $maximum !== null && $minimum > $maximum) {
            $this->invalid($path, 'Array minItems is greater than maxItems.');
        }

        if ($minimum !== null && $minimum > self::MAX_EXAMPLE_ITEMS) {
            $this->invalid($path, 'Array minimum exceeds the example size limit.');
        }
        $items = $this->isDefined($schema->items) ? $schema->items : null;
        if ($items === null) {
            return $minimum === null || $minimum === 0 ? [] : range(1, $minimum);
        }
        $cyclic = $this->repeatsReference($items);

        $minimum ??= min($cyclic ? 0 : 1, $maximum ?? 1);
        $maximum = min($maximum ?? ($minimum + self::DEFAULT_ITEMS_SPAN), $cyclic ? $minimum : self::MAX_EXAMPLE_ITEMS);
        $unique = $schema->uniqueItems === true;
        if ($unique && $maximum > 0) {
            $domain = $this->finiteDomain($items, $path);
            if ($domain !== null) {
                $maximum = min($maximum, count($domain));
                if ($minimum > $maximum) {
                    $this->invalid($path, 'uniqueItems cannot be satisfied with the item schema.');
                }

                return array_slice($this->randomizer->shuffleArray($domain), 0, $this->randomizer->getInt($minimum, $maximum));
            }
        }

        return $this->sampleItems($schema, $items, $path, $this->randomizer->getInt($minimum, $maximum));
    }

    /** @return list<mixed> */
    private function sampleItems(Schema $schema, Schema $items, string $path, int $count): array
    {
        $values = [];
        $seen = [];
        for ($attempt = 0; count($values) < $count; ++$attempt) {
            if ($attempt >= $count * 10) {
                $this->invalid($path, 'uniqueItems cannot be satisfied with the item schema.');
            }
            $value = $this->value($items, sprintf('%s[%d]', $path, count($values)));
            if ($schema->uniqueItems === true) {
                $key = serialize($value);
                if (array_key_exists($key, $seen)) {
                    continue;
                }
                $seen[$key] = true;
            }
            $values[] = $value;
        }

        return $values;
    }

    /**
     * @param array<string, true> $seen
     * @return list<mixed>|null
     */
    private function finiteDomain(Schema $items, string $path, array $seen = []): ?array
    {
        if ($this->isDefined($items->example)) {
            return [$items->example];
        }
        $rule = $this->rule($items);
        if ($rule !== null) {
            $custom = $this->rules[$rule];

            $dynamic = is_string($custom) ? class_exists($custom) : is_callable($custom);

            return $dynamic ? null : [$custom];
        }
        if ($this->hasDirectEnum($items)) {
            $values = [];
            foreach ($this->enumValues($items->enum, $path) as $value) {
                $values[serialize($value)] = $value;
            }

            return array_values($values);
        }
        if ($this->useDefault($items)) {
            return [$items->default];
        }
        $ref = $items->ref;
        if (is_string($ref) && $this->isDefined($ref)) {
            if (array_key_exists($ref, $seen) || in_array($ref, $this->refStack, true)) {
                return null;
            }
            $seen[$ref] = true;

            return $this->finiteDomain($this->target($ref, $path), $path, $seen);
        }
        if ($this->isDefined($items->allOf)) {
            $scalar = $this->scalarSchema($items, $path);

            return $scalar === null ? null : $this->finiteDomain($scalar, $path, $seen);
        }
        foreach (['oneOf', 'anyOf'] as $key) {
            if (!$this->isDefined($items->{$key}) || $this->isDefined($items->properties)) {
                continue;
            }

            return $this->alternativeDomain($items, $key, $path, $seen);
        }

        return $this->scalarDomain($items, $path);
    }

    /**
     * @param 'oneOf'|'anyOf' $key
     * @param array<string, true> $seen
     * @return list<mixed>|null
     */
    private function alternativeDomain(Schema $items, string $key, string $path, array $seen): ?array
    {
        $values = [];
        $duplicates = [];
        foreach ($items->{$key} as $branch) {
            $domain = $this->finiteDomain($branch, $path, $seen);
            if ($domain === null) {
                return null;
            }
            foreach ($domain as $value) {
                $id = serialize($value);
                if ($key === 'oneOf' && array_key_exists($id, $values)) {
                    $duplicates[$id] = true;
                }
                $values[$id] = $value;
                if (count($values) > self::MAX_EXAMPLE_ITEMS) {
                    return null;
                }
            }
        }

        return array_values(array_diff_key($values, $duplicates));
    }

    /** @return list<mixed>|null */
    private function scalarDomain(Schema $items, string $path): ?array
    {
        $type = $this->resolveType($items);
        if ($type === 'null') {
            return [null];
        }
        if ($type === 'boolean') {
            return [false, true];
        }
        if ($type === 'integer' && !$this->isDefined($items->multipleOf)) {
            list($low, $high) = $this->numberBounds($items, $path);
            if ($high - $low < self::MAX_EXAMPLE_ITEMS) {
                return range($low, $high);
            }
        }

        return null;
    }

    /** @return array{int|float, int|float} */
    private function numberBounds(Schema $schema, string $path): array
    {
        $minimum = $this->numericLimit($schema, $path, 1);
        $maximum = $this->numericLimit($schema, $path, -1);
        $minimum ??= $maximum === null ? 0 : $maximum - self::DEFAULT_NUMBER_SPAN;
        $maximum ??= $minimum + self::DEFAULT_NUMBER_SPAN;
        if ($this->resolveType($schema) === 'integer') {
            $minimum = is_int($minimum) ? $minimum : PHP_INT_MIN;
            $maximum = is_int($maximum) ? $maximum : PHP_INT_MAX;
        }
        if ($minimum > $maximum) {
            $this->invalid($path, 'Numeric minimum is greater than maximum.');
        }

        return [$minimum, $maximum];
    }

    private function numericLimit(Schema $schema, string $path, int $direction): int|float|null
    {
        $integer = $this->resolveType($schema) === 'integer';
        $lower = $direction === 1;
        $raw = $lower ? $schema->minimum : $schema->maximum;
        $exclusive = $lower ? $schema->exclusiveMinimum : $schema->exclusiveMaximum;
        $limit = $this->isDefined($raw) ? $this->bound($raw, $integer, $lower, $path) : null;
        if (!$this->isDefined($exclusive) || $exclusive === false) {
            return $limit;
        }
        if ($exclusive === true) {
            if ($limit === null) {
                $this->invalid($path, $lower ? 'exclusiveMinimum requires minimum when expressed as a boolean.' : 'exclusiveMaximum requires maximum when expressed as a boolean.');
            }

            return $integer && (float) $limit !== (float) $raw ? $limit : $this->step($limit, $direction, $integer, $path);
        }
        $strict = $this->step($this->bound($exclusive, $integer, !$lower, $path), $direction, $integer, $path);
        if ($limit === null) {
            return $strict;
        }

        return $lower ? max($limit, $strict) : min($limit, $strict);
    }

    private function number(Schema $schema, string $path): int|float
    {
        $integer = $this->resolveType($schema) === 'integer';
        list($minimum, $maximum) = $this->numberBounds($schema, $path);
        if ($this->isDefined($schema->multipleOf)) {
            $multipleOf = $schema->multipleOf;
            if ($multipleOf <= 0) {
                $this->invalid($path, 'multipleOf must be greater than zero.');
            }
            $low = (int) ceil($minimum / $multipleOf);
            $high = (int) floor($maximum / $multipleOf);
            if ($low > $high) {
                $this->invalid($path, sprintf('Numeric bounds contain no multiple of %s.', $multipleOf));
            }
            $value = $this->randomizer->getInt($low, $high) * $multipleOf;

            return $integer ? (int) round($value) : $value;
        }

        if ($integer) {
            return $this->randomizer->getInt((int) $minimum, (int) $maximum);
        }

        $value = $minimum + (($maximum - $minimum) * ($this->randomizer->getInt(0, PHP_INT_MAX) / PHP_INT_MAX));

        return min(max($value, $minimum), $maximum);
    }

    /**
     * Integer schemas keep `int` bounds: a float round-trip loses int64 precision and wraps on cast.
     */
    private function bound(int|float $value, bool $integer, bool $up, string $path): int|float
    {
        if (!$integer || is_int($value)) {
            return $value;
        }
        if ($value < PHP_INT_MIN || $value >= PHP_INT_MAX) {
            $this->invalid($path, sprintf('Integer bound %s exceeds the supported range.', $value));
        }

        return (int) ($up ? ceil($value) : floor($value));
    }

    private function step(int|float $number, int $direction, bool $integer, string $path): int|float
    {
        if (!$integer) {
            return $number + ($direction * max(1, abs($number)) * PHP_FLOAT_EPSILON);
        }
        $next = $number + $direction;
        if (!is_int($next)) {
            $this->invalid($path, 'Numeric bounds contain no integer value.');
        }

        return $next;
    }

    /** @return array{int, int|null} */
    private function stringBounds(Schema $schema, string $path): array
    {
        $minimum = $this->isDefined($schema->minLength) ? max(0, (int) $schema->minLength) : 0;
        $maximum = $this->isDefined($schema->maxLength) ? max(0, (int) $schema->maxLength) : null;
        if ($maximum !== null && $minimum > $maximum) {
            $this->invalid($path, 'String minLength is greater than maxLength.');
        }

        if ($minimum > self::MAX_EXAMPLE_LENGTH) {
            $this->invalid($path, 'String minimum exceeds the example size limit.');
        }
        if ($maximum !== null) {
            $maximum = min(self::MAX_EXAMPLE_LENGTH, $maximum);
        }

        return [$minimum, $maximum];
    }

    private function stringValue(Schema $schema, string $path): string
    {
        list($minimum, $maximum) = $this->stringBounds($schema, $path);
        $format = $this->isDefined($schema->format) ? $schema->format : null;
        $pattern = $this->isDefined($schema->pattern) ? $schema->pattern : null;
        if ($pattern !== null) {
            $candidate = $this->patternString($pattern, $minimum, $maximum, $path);
            if ($this->validFormat($candidate, $format)) {
                return $candidate;
            }
        }

        $value = match ($format) {
            'date' => $this->randomDate()->format('Y-m-d'),
            'date-time' => $this->randomDate()->format('Y-m-d\TH:i:s\Z'),
            'email' => $this->randomEmail($minimum, $maximum),
            'uuid' => $this->randomUuid(),
            default => $this->randomString($minimum, $maximum ?? min(self::MAX_EXAMPLE_LENGTH, $minimum + self::DEFAULT_LENGTH_SPAN)),
        };

        if (strlen($value) < $minimum || ($maximum !== null && strlen($value) > $maximum)
            || !$this->validFormat($value, $format) || ($pattern !== null && !$this->matchesPattern($value, $pattern))) {
            $this->invalid($path, sprintf('String constraints cannot be satisfied for format "%s".', $format));
        }

        return $value;
    }

    private function matchesPattern(string $value, string $pattern): bool
    {
        return preg_match('~' . str_replace('~', '\\~', $pattern) . '~u', $value) === 1;
    }

    private function validFormat(string $value, ?string $format): bool
    {
        return match ($format) {
            'date' => $this->validDate($value, 'Y-m-d'),
            'date-time' => $this->validDate($value, 'Y-m-d\TH:i:s\Z'),
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'uuid' => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1,
            default => true,
        };
    }

    private function validDate(string $value, string $format): bool
    {
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value);

        return $date !== false && $date->format($format) === $value;
    }

    private function randomEmail(int $minimum, ?int $maximum): string
    {
        $maximum ??= max($minimum, 20);
        $domain = match (true) {
            $maximum >= 13 => '@example.com',
            $maximum >= 6 => '@b.co',
            default => '@b.c',
        };

        $low = max(1, $minimum - strlen($domain));
        $high = min(64, $maximum - strlen($domain));

        return $this->bytesFromString('abcdefghijklmnopqrstuvwxyz', $this->randomizer->getInt($low, max($low, $high))) . $domain;
    }

    private function randomString(int $minimum, int $maximum): string
    {
        return $this->bytesFromString(self::ALPHANUMERIC, $this->randomizer->getInt($minimum, max($minimum, $maximum)));
    }

    /** Randomizer::getBytesFromString() requires PHP 8.3; composer allows 8.2. */
    private function bytesFromString(string $characters, int $length): string
    {
        $last = strlen($characters) - 1;
        $value = '';
        for ($index = 0; $index < $length; ++$index) {
            $value .= $characters[$this->randomizer->getInt(0, $last)];
        }

        return $value;
    }

    private function randomDate(): DateTimeImmutable
    {
        // 2000-01-01T00:00:00Z .. 2037-12-31T23:59:59Z
        $timestamp = $this->randomizer->getInt(946684800, 2145916799);

        return new DateTimeImmutable('@' . $timestamp);
    }

    private function randomUuid(): string
    {
        $bytes = $this->randomizer->getBytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }

    private function patternString(string $pattern, int $minimum, ?int $maximum, string $path): string
    {
        // Character classes and generated bytes are ASCII; reject multibyte input up front instead of failing the final match.
        if (preg_match('/[^\x20-\x7E]/', $pattern) === 1) {
            $this->invalid($path, sprintf('Pattern "%s" uses unsupported syntax: only ASCII patterns are supported.', $pattern));
        }
        $body = str_starts_with($pattern, '^') ? substr($pattern, 1) : $pattern;
        if (str_ends_with($body, '$')) {
            $prefix = substr($body, 0, -1);
            if ((strlen($prefix) - strlen(rtrim($prefix, '\\'))) % 2 === 0) {
                $body = $prefix;
            }
        }
        $tokenPattern = '/(\[[^\]]+\]|\\\\[dws]|\\\\.|[^\\\\\[\]{}+*?()|])(\{(\d+)(?:,(\d*))?\}|[+*?])?/u';
        $matched = preg_match_all($tokenPattern, $body, $tokens, PREG_SET_ORDER);
        if ($matched === false || $matched === 0) {
            $this->invalid($path, sprintf('Pattern "%s" cannot be converted to an example.', $pattern));
        }

        $consumed = '';
        $length = 0;
        /** @var list<array{characters: string, count: int, maximum: int|null}> $segments */
        $segments = [];
        foreach ($tokens as $token) {
            $consumed .= $token[0];
            $quantifier = $token[2] ?? '';
            $count = match ($quantifier) {
                '+', '' => 1,
                '*', '?' => 0,
                default => (int) ($token[3] ?? 0),
            };
            $segmentMaximum = match (true) {
                $quantifier === '+', $quantifier === '*' => null,
                $quantifier === '?' => 1,
                str_contains($quantifier, ',') => ($token[4] ?? '') === '' ? null : (int) $token[4],
                default => $count,
            };
            $segments[] = [
                'characters' => $this->patternCharacters($token[1], $path),
                'count' => $count,
                'maximum' => $segmentMaximum,
            ];
            $length += $count;
        }

        if ($consumed !== $body) {
            $this->invalid($path, sprintf('Pattern "%s" uses unsupported syntax.', $pattern));
        }
        if ($length > ($maximum ?? self::MAX_EXAMPLE_LENGTH)) {
            $this->invalid($path, sprintf('Pattern "%s" cannot satisfy maxLength.', $pattern));
        }

        // Grow quantified segments to a random total length within the string bounds; unbounded quantifiers can absorb any minLength.
        $bounded = $length;
        $unbounded = false;
        foreach ($segments as $segment) {
            if ($segment['maximum'] === null) {
                $unbounded = true;
            } else {
                $bounded += $segment['maximum'] - $segment['count'];
            }
        }
        $upper = $unbounded
            ? $maximum ?? (max($minimum, $length) + self::DEFAULT_LENGTH_SPAN)
            : min($bounded, $maximum ?? $bounded);
        if ($upper < $minimum) {
            $this->invalid($path, sprintf('Pattern "%s" cannot satisfy minLength.', $pattern));
        }
        $padding = $this->randomizer->getInt(max($minimum, $length), min($upper, self::MAX_EXAMPLE_LENGTH)) - $length;
        for ($index = count($segments) - 1; $index >= 0 && $padding > 0; --$index) {
            $available = $segments[$index]['maximum'] === null
                ? $padding
                : $segments[$index]['maximum'] - $segments[$index]['count'];
            $growth = min($padding, $available);
            $segments[$index]['count'] += $growth;
            $padding -= $growth;
        }

        $value = '';
        foreach ($segments as $segment) {
            $value .= $this->bytesFromString($segment['characters'], $segment['count']);
        }

        if (!$this->matchesPattern($value, $pattern)) {
            $this->invalid($path, sprintf('Pattern "%s" cannot be converted to a matching example.', $pattern));
        }

        return $value;
    }

    /**
     * Expands a pattern token into the set of characters it may produce.
     */
    private function patternCharacters(string $token, string $path): string
    {
        if (str_starts_with($token, '[')) {
            if (str_starts_with($token, '[^')) {
                $this->invalid($path, 'Negated character classes are not supported for example generation.');
            }
            $class = substr($token, 1, -1);
            $characters = '';
            for ($index = 0, $length = strlen($class); $index < $length; ++$index) {
                $character = $class[$index];
                if ($character === '\\' && $index + 1 < $length) {
                    $characters .= $this->patternCharacters('\\' . $class[++$index], $path);
                } elseif ($index + 2 < $length && $class[$index + 1] === '-') {
                    $characters .= $this->range($character, $class[$index + 2]);
                    $index += 2;
                } else {
                    $characters .= $character;
                }
            }

            return $characters;
        }

        return match ($token) {
            '\\d' => '0123456789',
            '\\w' => self::ALPHANUMERIC . '_',
            '\\s' => ' ',
            '.' => self::ALPHANUMERIC,
            default => str_starts_with($token, '\\') ? substr($token, 1) : $token,
        };
    }

    private function range(string $from, string $to): string
    {
        $characters = '';
        foreach (range(ord($from), ord($to)) as $code) {
            $characters .= chr($code);
        }

        return $characters;
    }

    /** @return non-empty-list<mixed> */
    private function enumValues(mixed $enum, string $path): array
    {
        if (is_string($enum) && is_a($enum, UnitEnum::class, true)) {
            $enum = $enum::cases();
        }
        $values = [];
        foreach (is_array($enum) ? $enum : [$enum] as $value) {
            $values[] = match (true) {
                $value instanceof BackedEnum => $value->value,
                $value instanceof UnitEnum => $value->name,
                default => $value,
            };
        }

        if ($values === []) {
            $this->invalid($path, 'Enum does not contain a supported example value.');
        }

        return $values;
    }

    private function isDefined(mixed $value): bool
    {
        return $value !== Generator::UNDEFINED;
    }

    private function invalid(string $path, string $message): never
    {
        throw new InvalidOpenApiDefinitionException([sprintf('%s: %s', $path, $message)]);
    }
}
