<?php

declare(strict_types=1);

namespace Litalico\EgR2\Http\Requests;

use BackedEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use InvalidArgumentException;
use Litalico\EgR2\Services\FieldNameResolver;
use Litalico\EgR2\Services\SchemaTypeResolver;
use OpenApi\Annotations\Schema;
use OpenApi\Attributes\Property;
use OpenApi\Generator;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionEnum;
use ReflectionException;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use stdClass;
use function array_key_exists;
use function is_array;

/**
 * If the OpenApi attribute is embedded in the form request class along  with the Property addition,
 * the magic method of the Form Request class will be overridden,
 * but this Trait will reflect the request for its own added Property.
 * @package Litalico\EgR2\Http\Requests
 * Ignore PHPStan error as this is called from production code.
 * @phpstan-ignore-next-line
 */
trait FormRequestPropertyHandlerTrait
{
    /**
     * Handle a passed validation attempt.
     * @see https://readouble.com/laravel/10.x/en/validation.html#preparing-input-for-validation
     * @return void
     * @throws ReflectionException
     */
    protected function passedValidation(): void
    {
        // Keep Laravel's escaped path handling while excluding unvalidated array children.
        $validator = app('validator')->make($this->validator?->validated() ?? request()->all(), []);
        $this->hydrateProperties($this, $validator, '', []);
    }

    /** @param list<string> $ancestors */
    private function hydrateProperties(object $target, Validator $validator, string $prefix, array $ancestors): void
    {
        $ancestors[] = $target::class;
        $class = new ReflectionClass($target);
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $owner = $property->getDeclaringClass();
            if ($property->isStatic() || ($target instanceof FormRequest && !$owner->isSubclassOf(FormRequest::class))) {
                continue;
            }

            $field = $prefix . FieldNameResolver::resolve($property);
            $nested = NestedSchema::resolve($property, $ancestors, FormRequest::class);
            $rules = app('validator')->make([], [$field => []])->getRules();
            $key = array_key_first($rules);
            if ($key === null) {
                continue;
            }
            $raw = $validator->getValue($key);
            if ($nested === null) {
                if (($this->validator !== null && !array_key_exists($key, $this->validator->getRules())) ||
                    ($prefix !== '' && $property->getAttributes(Schema::class, ReflectionAttribute::IS_INSTANCEOF) === [])) {
                    $raw = null;
                }
                $property->setValue($target, $this->getDefaultValueFromProperty($target, $property, $raw));

                continue;
            }

            // Laravel may omit an empty object from validated() when it has child rules.
            if ($this->validator !== null && array_key_exists($key, $this->validator->getRules())) {
                $raw = $this->validator->getValue($key);
            }
            if ($raw === null && $property->getType()->allowsNull()) {
                $property->setValue($target, null);

                continue;
            }
            if ($raw === null && $property->isInitialized($target)) {
                continue;
            }
            $value = $nested->newInstance();
            $this->hydrateProperties($value, $validator, $field . '.', $ancestors);
            $property->setValue($target, $value);
        }
    }

    private function getDefaultValueFromProperty(object $target, ReflectionProperty $property, mixed $requestValue): mixed
    {
        $propertyType = $property->getType();
        if (is_array($requestValue)) {
            $requestValue = app('validator')->make(['value' => $requestValue], ['value' => []])->validated()['value'];
        }
        if ($requestValue !== null) {
            return $this->normalizeValueToType($requestValue, $propertyType);
        }

        $defaultValue = $this->getPropertyDefaultValue($property);
        if ($defaultValue !== Generator::UNDEFINED && $defaultValue !== null) {
            return $this->normalizeValueToType($defaultValue, $propertyType);
        }

        if ($property->isInitialized($target)) {
            return $property->getValue($target);
        }

        return $this->initialValue($propertyType);
    }

    /**
     * Get the default value from the Property attribute if it exists.
     *
     * @param ReflectionProperty $property
     */
    private function getPropertyDefaultValue(ReflectionProperty $property): mixed
    {
        $attributes = $property->getAttributes(Property::class, ReflectionAttribute::IS_INSTANCEOF);

        if (!isset($attributes[0])) {
            return null;
        }

        $instance = $attributes[0]->newInstance();
        if (SchemaTypeResolver::isNullable($instance)) {
            return $instance->default;
        }

        return null;
    }

    /**
     * Normalize a value to match the declared property type.
     *
     * @param ReflectionType|null $type
     */
    private function normalizeValueToType(mixed $value, ReflectionType|null $type): mixed
    {
        if ($type === null) {
            return $value;
        }

        if ($value === null) {
            return null;
        }

        if (!($type instanceof ReflectionNamedType)) {
            return $value;
        }

        if (!$type->isBuiltin()) {
            $class = $type->getName();
            if (is_a($class, BackedEnum::class, true) && !$value instanceof $class) {
                $backing = (new ReflectionEnum($class))->getBackingType();

                return $class::from($backing?->getName() === 'int' ? (int) $value : $value);
            }

            return $value;
        }

        return match ($type->getName()) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'string' => (string) $value,
            'object' => (object) $value,
            'array' => is_array($value) ? $value : [$value],
            default => $value,
        };
    }

    /**
     * @param ReflectionType|null $type
     * @throws ReflectionException
     */
    private function initialValue(?ReflectionType $type): mixed
    {
        if ($type === null) {
            return null;
        }

        if ($type->allowsNull()) {
            return null;
        }

        if (!($type instanceof ReflectionNamedType)) {
            throw new InvalidArgumentException('The type must be an instance of ReflectionNamedType.');
        }

        if (!$type->isBuiltin()) {
            throw new InvalidArgumentException("Expected a FormRequest or schema class, got {$type->getName()}.");
        }

        return match ($type->getName()) {
            'array' => [],
            'int' => 0,
            'float' => 0.0,
            'object' => new stdClass(),
            'bool' => false,
            default => ''
        };
    }
}
