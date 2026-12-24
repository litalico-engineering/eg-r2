<?php

declare(strict_types=1);

namespace Litalico\EgR2\Http\Requests;

use Litalico\EgR2\Exceptions\InvalidOpenApiDefinitionException;
use OpenApi\Attributes\Schema;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use function array_filter;
use function in_array;
use function is_array;
use function is_string;

final class NestedSchema
{
    /**
     * @param list<string> $ancestors
     * @param class-string|null $fallbackBase
     * @return ReflectionClass<object>|null The nested class, or null if the property should not be traversed.
     */
    public static function resolve(ReflectionProperty $property, array $ancestors, ?string $fallbackBase = null): ?ReflectionClass
    {
        $type = $property->getType();
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        $name = $type->getName() === 'self' ? $property->getDeclaringClass()->getName() : $type->getName();
        if (!class_exists($name) || enum_exists($name)) {
            return null;
        }
        $class = new ReflectionClass($name);
        if ($class->getAttributes(Schema::class) === [] && ($fallbackBase === null || !$class->isSubclassOf($fallbackBase))) {
            return null;
        }

        if (in_array($class->getName(), $ancestors, true)) {
            throw new InvalidOpenApiDefinitionException(["{$property->getName()}: Circular nested schema."]);
        }

        return $class;
    }

    /**
     * Parses the required fields from the given reflection class's Schema.
     * This method recursively checks parent classes and traits.
     * It returns an array of required fields.
     * @param ReflectionClass<object> $refClass The reflection class to parse the required fields from.
     * @return array<string> The required fields parsed from the Schema of the given reflection class.
     */
    public static function required(ReflectionClass $refClass): array
    {
        $parent = $refClass->getParentClass();
        $requires = $parent === false ? [] : self::required($parent);

        foreach ($refClass->getTraits() as $trait) {
            $requires = [...$requires, ...self::required($trait)];
        }

        foreach ($refClass->getAttributes(Schema::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            // swagger-php uses a string sentinel when required is omitted.
            $fields = get_object_vars($attribute->newInstance())['required'] ?? null;
            if (is_array($fields)) {
                $requires = [...$requires, ...array_filter($fields, is_string(...))];
            }
        }

        return array_values(array_unique($requires));
    }
}
