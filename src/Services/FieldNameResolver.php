<?php

declare(strict_types=1);

namespace Litalico\EgR2\Services;

use OpenApi\Attributes\Parameter;
use OpenApi\Attributes\Property;
use OpenApi\Generator;
use ReflectionAttribute;
use ReflectionProperty;

/**
 * Resolves the request field name of a PHP property.
 */
final class FieldNameResolver
{
    public static function resolve(ReflectionProperty $property): string
    {
        $properties = $property->getAttributes(Property::class, ReflectionAttribute::IS_INSTANCEOF);
        foreach ($properties as $attribute) {
            $name = $attribute->newInstance()->property;
            if ($name !== Generator::UNDEFINED && $name !== '') { /** @phpstan-ignore-line */
                return $name;
            }
        }

        return self::resolveParameterOrPhpName($property);
    }

    public static function resolveParameterOrPhpName(ReflectionProperty $property): string
    {
        $parameters = $property->getAttributes(Parameter::class, ReflectionAttribute::IS_INSTANCEOF);
        foreach ($parameters as $attribute) {
            $normalized = self::normalizeParameterName($attribute->newInstance());
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return $property->getName();
    }

    public static function resolveParameterName(Parameter $parameter, ReflectionProperty $property): string
    {
        return self::normalizeParameterName($parameter) ?? $property->getName();
    }

    private static function normalizeParameterName(Parameter $parameter): ?string
    {
        $name = $parameter->name;
        if ($name === Generator::UNDEFINED) { /** @phpstan-ignore-line */
            return null;
        }

        $normalized = str_ends_with($name, '[]') ? substr($name, 0, -2) : $name;

        return $normalized !== '' ? $normalized : null;
    }
}
