<?php

declare(strict_types=1);

namespace Litalico\EgR2\Http\Requests;

use BackedEnum;
use Illuminate\Contracts\Validation\InvokableRule;
use Illuminate\Contracts\Validation\Rule as LegacyRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\In;
use Litalico\EgR2\Exceptions\InvalidOpenApiDefinitionException;
use Litalico\EgR2\Rules\Integer;
use Litalico\EgR2\Rules\TextBoolean;
use Litalico\EgR2\Services\FieldNameResolver;
use Litalico\EgR2\Services\SchemaTypeResolver;
use OpenApi\Annotations\Schema as AnnotationSchema;
use OpenApi\Attributes\Parameter;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;
use OpenApi\Generator;
use ReflectionClass;
use ReflectionEnum;
use ReflectionException;
use ReflectionNamedType;
use ReflectionProperty;
use function array_key_exists;
use function count;
use function enum_exists;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;

/**
 * A trait used to generate Laravel validation rules from OpenApiAttributes.
 * @package Litalico\EgR2\Http\Requests
 *
 * Ignore PHPStan error as this is called from production code.
 * @phpstan-ignore-next-line
 */
trait RequestRuleGeneratorTrait
{
    /**
     * Returns Laravel validation rules converted from OpenApiAttributes.
     * @return array<string, list<ConditionalRules|ValidationRule|LegacyRule|InvokableRule|Enum|In|int|string>>
     * @throws ReflectionException
     */
    public function rules(): array
    {
        return $this->convertRules(new ReflectionClass($this));
    }

    /**
     * @param ReflectionClass<object> $refClass
     * @param list<string> $parents
     * @param list<string> $ancestors
     * @return array<string, list<ConditionalRules|ValidationRule|LegacyRule|InvokableRule|Enum|In|int|string>>
     */
    private function convertRules(ReflectionClass $refClass, array $parents = [], array $ancestors = []): array
    {
        $rules = [];
        $ancestors[] = $refClass->getName();
        $requires = NestedSchema::required($refClass);

        $errorMessages = [];

        foreach ($refClass->getProperties(ReflectionProperty::IS_PUBLIC) as $phpProperty) {
            if ($phpProperty->isStatic()) {
                continue;
            }
            $nested = NestedSchema::resolve($phpProperty, $ancestors);
            if ($nested !== null) {
                $name = FieldNameResolver::resolve($phpProperty);
                $path = [...$parents, $name];
                $constraints = [];
                if (in_array($name, $requires, true)) {
                    $constraints[] = $parents === [] ? 'present' : 'present_unless:' . implode('.', $parents) . ',null';
                }
                if ($phpProperty->getType()->allowsNull()) {
                    $constraints[] = 'nullable';
                }
                $constraints[] = 'array';
                $rules = $this->mergeRules($rules, [implode('.', $path) => $constraints]);
                $rules = $this->mergeRules($rules, $this->convertRules($nested, $path, $ancestors));

                continue;
            }

            list($propertyRules, $definedSchemas) = $this->collectPropertyRules($phpProperty, $parents, $requires);
            $rules = $this->mergeRules($rules, $propertyRules);
            // Nested DTOs historically allow wider PHP types than their input schema.
            if ($parents !== []) {
                continue;
            }
            foreach ($definedSchemas as $definedSchema) {
                $errorMessages = [
                    ...$errorMessages,
                    ...$this->checkDiffInPropertyAndSchema(
                        $phpProperty,
                        SchemaTypeResolver::acceptsNull($definedSchema),
                        ($definedSchema->x['mimes'] ?? null) !== null ? null : SchemaTypeResolver::baseType($definedSchema)
                    ),
                ];
            }
        }

        // Error if there is a conflict between the property and OpenAPI definition
        if (count($errorMessages) >= 1) {
            throw new InvalidOpenApiDefinitionException($errorMessages);
        }

        return $rules;
    }

    /**
     * @param array<string> $parentNames
     * @param array<string> $requires
     * @return array{array<string, list<ConditionalRules|ValidationRule|LegacyRule|InvokableRule|Enum|In|int|string>>, list<AnnotationSchema>}
     */
    private function collectPropertyRules(
        ReflectionProperty $phpProperty,
        array $parentNames,
        array $requires,
    ): array {
        $rules = [];
        $definedSchemas = [];
        /** @var list<Schema> $schemas */
        $schemas = [];
        /** @var list<Parameter> $parameters */
        $parameters = [];

        foreach ($phpProperty->getAttributes() as $attribute) {
            $obj = $attribute->newInstance();

            if ($obj instanceof Property) {
                if ($obj->property === Generator::UNDEFINED || $obj->property === '') { /** @phpstan-ignore-line */
                    $obj->property = FieldNameResolver::resolveParameterOrPhpName($phpProperty);
                }
                $rules = $this->mergeRules($rules, $this->parseField($obj, $parentNames, $requires));
                $definedSchemas[] = $obj;
            } elseif ($obj instanceof Schema) {
                $schemas[] = $obj;
            } elseif ($obj instanceof Parameter) {
                $parameters[] = $obj;
            }
        }

        $parameterTargets = $parameters !== [] ? $parameters : [null];
        foreach ($schemas as $schema) {
            foreach ($parameterTargets as $parameter) {
                $targetSchema = clone $schema;
                $targetSchema->title = $parameter !== null
                    ? FieldNameResolver::resolveParameterName($parameter, $phpProperty)
                    : $phpProperty->getName();
                $schemaRequires = $requires;
                // Combination of Schema and Parameter is processed after merging.
                if ($parameter !== null) {
                    if ($parameter->required === true) {
                        $schemaRequires[] = $targetSchema->title;
                    }
                    // Manual copy because subsequent merge process does not include x
                    if ($parameter->x !== Generator::UNDEFINED) {   /** @phpstan-ignore-line */
                        $targetSchema->x = $parameter->x;
                    }
                    $targetSchema->merge([$parameter]);
                }
                $rules = $this->mergeRules($rules, $this->parseField($targetSchema, $parentNames, $schemaRequires));
                $definedSchemas[] = $targetSchema;
            }
        }

        return [$rules, $definedSchemas];
    }

    /**
     * @param array<string> $parents
     * @param array<string> $requires
     * @return array<string, list<ConditionalRules|ValidationRule|LegacyRule|InvokableRule|Enum|In|int|string>>
     */
    private function parseField(AnnotationSchema $schema, array $parents, array $requires): array
    {
        if ($parents === []) {
            return $this->parseSchema($schema, [], $requires);
        }

        $rules = $this->parseSchema($schema, $parents);
        $name = $this->getPropertyName($schema);
        if (in_array($name, $requires, true)) {
            // required_with ignores an empty parent, which still needs its required children.
            $presence = SchemaTypeResolver::acceptsNull($schema) || in_array(SchemaTypeResolver::baseType($schema), ['object', 'array'], true)
                ? 'present_unless' : 'required_unless';
            $parent = implode('.', $parents);
            array_unshift($rules["{$parent}.{$name}"], "{$presence}:{$parent},null");
        }

        return $rules;
    }

    /**
     * @param array<string, list<ConditionalRules|ValidationRule|LegacyRule|InvokableRule|Enum|In|int|string>> $rules
     * @param array<string, list<ConditionalRules|ValidationRule|LegacyRule|InvokableRule|Enum|In|int|string>> $newRules
     * @return array<string, list<ConditionalRules|ValidationRule|LegacyRule|InvokableRule|Enum|In|int|string>>
     */
    private function mergeRules(array $rules, array $newRules): array
    {
        foreach ($newRules as $name => $_) {
            if (array_key_exists($name, $rules)) {
                throw new InvalidOpenApiDefinitionException(["$name: Duplicate field definition."]);
            }
        }

        return $rules + $newRules;
    }

    /**
     * Compares the property and schema definitions and returns an array of error messages if there are discrepancies.
     * This method checks if the nullable definition and the type definition of the property and the schema match.
     * If they don't match, it adds an error message to the array for each discrepancy.
     *
     * @param ReflectionProperty $property The property to compare with the schema.
     * @param bool $schemaNullable Indicates whether the schema definition is nullable or not.
     * @param string|non-empty-array<string>|null $schemaTypeName The type definition of the schema. null when undefined or null-only; the type check is skipped.
     * @return list<string> An array of error messages indicating the discrepancies between the property and the schema.
     */
    private function checkDiffInPropertyAndSchema(
        ReflectionProperty $property,
        bool $schemaNullable,
        string|array|null $schemaTypeName,
    ): array {
        $propertyType = $property->getType();
        if (!$propertyType instanceof ReflectionNamedType) {
            return [];
        }
        $propertyTypeName = $propertyType->getName();
        if (enum_exists($propertyTypeName)) {
            $propertyTypeName = (new ReflectionEnum($propertyTypeName))->getBackingType()?->getName() ?? $propertyTypeName;
        }
        $isPropertyNullable = $propertyType->allowsNull();

        $errorMessages = [];

        if ($isPropertyNullable !== $schemaNullable) {
            $errorMessages[] = "{$property->getName()}: Nullable definitions are different in property and schema. ";
        }

        $allowedTypes = match ($schemaTypeName) {
            'integer' => ['int'],
            'boolean' => ['bool'],
            'number' => ['float', 'int'],
            'object' => ['array', 'object'],
            default => [$schemaTypeName],
        };
        if (is_string($schemaTypeName) && !in_array($propertyTypeName, $allowedTypes, true)) {
            $errorMessages[] = "{$property->getName()}: Type definitions are different in property and schema. ";
        }

        return $errorMessages;
    }

    /**
     * Recursively analyzes the given schema and generates Laravel validation rules.
     * This method handles different types of schemas (array, object, others) and generates appropriate validation rules.
     * It also takes into account the required fields in the schema.
     *
     * @param AnnotationSchema $schema The schema to analyze.
     * @param array<string> $parentNames An array of parent names used for nested schemas.
     * @param array<string> $requires An array of required fields in the schema.
     * @return array<string, list<ConditionalRules|ValidationRule|LegacyRule|InvokableRule|Enum|In|int|string>> The generated Laravel validation rules.
     */
    private function parseSchema(AnnotationSchema $schema, array $parentNames = [], array $requires = []): array
    {
        $result = [];

        if (SchemaTypeResolver::is($schema, 'array')) {
            // arraySet your own rules
            $required = in_array($this->getPropertyName($schema), $requires, true);
            $result += $this->convertRule($schema, $parentNames, $required);
            // Set rules for child elements contained in array
            $parentNames[] = $this->getPropertyName($schema) . '.*';
            if ($schema->items->properties !== Generator::UNDEFINED) {  /** @phpstan-ignore-line */
                /** @phpstan-ignore-next-line To determine the default value Generator::UNDEFINED */
                $itemRequires = is_array($schema->items->required) ? $schema->items->required : [];
                foreach ($schema->items->properties as $innerProperty) {
                    $this->assertInlinePropertyHasName($innerProperty, $parentNames);
                    $result = $this->mergeRules($result, $this->parseSchema($innerProperty, $parentNames, $itemRequires));
                }
                /** @phpstan-ignore-next-line To determine the default value Generator::UNDEFINED */
            } else {
                $ruleName = implode('.', $parentNames + [$this->getPropertyName($schema)]);
                $result[$ruleName] = array_values($this->convertRule($schema->items, $parentNames))[0];
            }
        } elseif (SchemaTypeResolver::is($schema, 'object')) {
            $propertyName = $this->getPropertyName($schema);
            $result += $this->convertRule($schema, $parentNames, in_array($propertyName, $requires, true));
            $parentNames[] = $propertyName;
            /** @phpstan-ignore-next-line To determine the default value Generator::UNDEFINED */
            $objectRequires = is_array($schema->required) ? $schema->required : [];
            if (!is_array($schema->properties)) {
                return $result;
            }
            foreach ($schema->properties as $innerProperty) {
                $this->assertInlinePropertyHasName($innerProperty, $parentNames);
                $result = $this->mergeRules($result, $this->parseSchema($innerProperty, $parentNames, $objectRequires));
            }
        } else {
            $required = in_array($this->getPropertyName($schema), $requires, true);
            $result += $this->convertRule($schema, $parentNames, $required);
        }

        return $result;
    }

    /**
     * @param array<string> $parentNames
     */
    private function assertInlinePropertyHasName(AnnotationSchema $schema, array $parentNames): void
    {
        if (!$schema instanceof Property || $schema->property === Generator::UNDEFINED || $schema->property === '') { /** @phpstan-ignore-line */
            $parentPath = implode('.', $parentNames);

            throw new InvalidOpenApiDefinitionException(["{$parentPath}: Inline property name is required."]);
        }
    }

    /**
     * Retrieves the property name from the given Schema.
     * Property schemas use their property; other schemas store the resolved name in title.
     *
     * @param AnnotationSchema $schema The schema to retrieve the property name from.
     * @return string The property name retrieved from the Schema.
     */
    private function getPropertyName(AnnotationSchema $schema): string
    {
        if ($schema instanceof Property) {
            return $schema->property;
        }

        return $schema->title;
    }

    /**
     * Converts the given OpenApiSchema into Laravel validation rules.
     * This method analyzes the schema and generates appropriate validation rules based on its properties.
     * It takes into account whether the schema is nullable and whether it is required.
     *
     * @param AnnotationSchema $schema The OpenApiSchema to convert into Laravel validation rules.
     * @param array<string> $names An array of parent names used for nested schemas.
     * @param bool $required Indicates whether the schema is required or not.
     * @return array<string, list<ConditionalRules|ValidationRule|LegacyRule|InvokableRule|Enum|In|string>> The generated Laravel validation rules.
     */
    protected function convertRule(AnnotationSchema $schema, array $names = [], bool $required = false): array
    {
        $rules = [];

        // Check if the schema value accepts null (enum-aware in OpenAPI 3.1)
        $nullable = SchemaTypeResolver::acceptsNull($schema);
        $type = SchemaTypeResolver::baseType($schema);
        if ($nullable) {
            $rules[] = 'nullable';
        }

        // Check if the field is required. If it is, ensure the key is present.
        if ($required) {
            if ($type === 'object') {
                $rules[] = 'present';
            } else {
                // The path parameter etc. is treated as true for required, but the value may be null in some cases.
                if (!$nullable) {
                    // If type is array, set to `present`.
                    $requireRule = $type === 'array' ? 'present' : 'required';
                    // In the case of a nested structure, it is required only when the parent element exists.
                    $rules[] = $names !== [] ? 'required_with:' . implode('.', $names) : $requireRule;
                }
            }
        }

        // Specify the type of the schema
        if (($schema->x['mimes'] ?? null) === null && in_array($type, ['string', 'number', 'integer', 'boolean', 'array', 'object'], true)) {
            $root = explode('.', $names[0] ?? $this->getPropertyName($schema), 2)[0];
            $json = $this->isJson() && ($this->json()->has($root) ||
                (!$this->query->has($root) && !is_string($this->route($root))));
            if ($type === 'integer' && $json) {
                $rules[] = new Integer();
            }
            $rules[] = match ($type) {
                'number' => 'numeric',
                'object' => 'array',
                'boolean' => $json ? 'boolean' : TextBoolean::forField(implode('.', [...$names, $this->getPropertyName($schema)])),
                default => $type,
            };
        }

        // Apply specific Laravel validation rules based on the schema properties
        $ignorePattern = false;
        if ($schema->x !== Generator::UNDEFINED) {  /** @phpstan-ignore-line */
            foreach ($schema->x as $ruleName => $rule) {
                if ($ruleName === 'date_format') {
                    $rules[] = "$ruleName:$rule";
                    // The following specifications are included in the validation rules and therefore reset
                    $schema->maximum = Generator::UNDEFINED; /** @phpstan-ignore-line */
                    $schema->maxLength = Generator::UNDEFINED; /** @phpstan-ignore-line */
                    $schema->minimum = Generator::UNDEFINED; /** @phpstan-ignore-line */
                    $schema->minLength = Generator::UNDEFINED; /** @phpstan-ignore-line */
                    $schema->pattern = Generator::UNDEFINED; /** @phpstan-ignore-line */
                }
                if ($ruleName === 'mimes') {
                    $rules[] = 'file';
                    $rules[] = "$ruleName:$rule";
                }
                if ($ruleName === 'pattern') {
                    // Prefer regular expressions for Laravel
                    $ignorePattern = true;
                    $rules[] = sprintf('regex:%s', $rule);
                }
                if ($ruleName === 'validation' && $rule !== '') {
                    $validationRules = match (true) {
                        is_array($rule) => [...$rule],
                        default => [$rule],
                    };
                    foreach ($validationRules as $validationRule) {
                        $rules[] = ValidationRuleResolver::resolve($validationRule);
                    }
                }
            }
        }

        // Apply enum
        if ($schema->enum !== Generator::UNDEFINED) {   /** @phpstan-ignore-line */
            if (is_string($schema->enum)) {
                $rules[] = new Enum($schema->enum);
            } else {
                $values = [];
                foreach ($schema->enum as $value) {
                    // null cannot be expressed by the `in` rule; it is handled by the `nullable` rule.
                    if ($value === null) {
                        continue;
                    }
                    if (is_string($value) && enum_exists($value)) {
                        foreach ($value::cases() as $case) {
                            $values[] = $case instanceof BackedEnum ? $case->value : $case->name;
                        }
                    } else {
                        $values[] = $value;
                    }
                }
                $rules[] = Rule::in($values);
            }
        }

        // Maximum number
        if ($schema->maximum !== Generator::UNDEFINED) {    /** @phpstan-ignore-line */
            $rules[] = 'max:' . $schema->maximum;
        }

        // Maximum number of characters
        if ($schema->maxLength !== Generator::UNDEFINED) {  /** @phpstan-ignore-line */
            $rules[] = 'max:' . $schema->maxLength;
        }

        // Minimum number
        if ($schema->minimum !== Generator::UNDEFINED) {    /** @phpstan-ignore-line */
            $rules[] = 'min:' . $schema->minimum;
        }

        // Minimum number of characters
        if ($schema->minLength !== Generator::UNDEFINED) {  /** @phpstan-ignore-line */
            $rules[] = 'min:' . $schema->minLength;
        }

        // Maximum number of elements
        if ($schema->maxItems !== Generator::UNDEFINED) {   /** @phpstan-ignore-line */
            $rules[] = 'max:' . $schema->maxItems;
        }

        // Minimum number of elements
        if ($schema->minItems !== Generator::UNDEFINED) {   /** @phpstan-ignore-line */
            $rules[] = 'min:' . $schema->minItems;
        }

        // Regular expression
        if (!$ignorePattern &&
            $schema->pattern !== Generator::UNDEFINED   /** @phpstan-ignore-line */
        ) {
            // Skip escaped pairs so an existing \/ stays escaped.
            $pattern = preg_replace('~\\\\.(*SKIP)(*F)|/~s', '\/', $schema->pattern);
            $rules[] = sprintf('regex:/%s/', $pattern);
        }

        $names[] = $this->getPropertyName($schema);

        $ruleName = implode('.', $names);

        return [$ruleName => $rules];
    }
}
