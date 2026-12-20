<?php

declare(strict_types=1);

namespace Tests\Unit;

use Litalico\EgR2\Services\FieldNameResolver;
use OpenApi\Attributes\Parameter;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\QueryParameter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\Fixtures\Attributes\ExtendedProperty;
use Tests\TestCase;

#[CoversClass(FieldNameResolver::class)]
class FieldNameResolverTest extends TestCase
{
    #[Test]
    public function resolvesExplicitPropertyNameBeforeParameterAndPhpName(): void
    {
        setup:
        $fixture = new class
        {
            #[ExtendedProperty(property: 'explicit'), Parameter(name: 'other')]
            public string $subclass;
        };
        $class = new ReflectionClass($fixture);

        when:
        $actual = FieldNameResolver::resolve($class->getProperty('subclass'));

        then:
        self::assertSame('explicit', $actual);
    }

    #[Test]
    public function fallsBackToParameterNameWithoutSingleTrailingBrackets(): void
    {
        setup:
        $fixture = new class
        {
            #[Property(property: '', type: 'string'), Parameter(name: 'part[]name[]')]
            public string $emptyProperty;

            #[QueryParameter(name: 'ids[]')]
            public array $values;
        };
        $class = new ReflectionClass($fixture);

        when:
        $emptyPropertyName = FieldNameResolver::resolve($class->getProperty('emptyProperty'));
        $valuesName = FieldNameResolver::resolve($class->getProperty('values'));

        then:
        self::assertSame('part[]name', $emptyPropertyName);
        self::assertSame('ids', $valuesName);
    }

    #[Test]
    public function fallsBackToPhpPropertyNameWhenParameterNameIsOmittedEmptyOrOnlyBrackets(): void
    {
        setup:
        $fixture = new class
        {
            #[Parameter]
            public string $unnamedParameter;

            #[Parameter(name: '')]
            public string $emptyParameter;

            #[Parameter(name: '[]')]
            public array $onlyBracketsParameter;
        };
        $class = new ReflectionClass($fixture);

        when:
        $unnamed = FieldNameResolver::resolve($class->getProperty('unnamedParameter'));
        $empty = FieldNameResolver::resolve($class->getProperty('emptyParameter'));
        $onlyBrackets = FieldNameResolver::resolve($class->getProperty('onlyBracketsParameter'));

        then:
        self::assertSame('unnamedParameter', $unnamed);
        self::assertSame('emptyParameter', $empty);
        self::assertSame('onlyBracketsParameter', $onlyBrackets);
    }

    #[Test]
    public function resolvesParameterOrPhpNameIgnoringExplicitPropertyName(): void
    {
        setup:
        $fixture = new class
        {
            #[Property(property: 'body_code'), Parameter(name: 'query_code[]')]
            public string $phpCode;

            #[Property(property: 'body_only')]
            public string $fallbackName;
        };
        $class = new ReflectionClass($fixture);

        when:
        $phpCodeName = FieldNameResolver::resolveParameterOrPhpName($class->getProperty('phpCode'));
        $fallbackName = FieldNameResolver::resolveParameterOrPhpName($class->getProperty('fallbackName'));

        then:
        self::assertSame('query_code', $phpCodeName);
        self::assertSame('fallbackName', $fallbackName);
    }

    #[Test]
    public function resolvesSpecificParameterNameOrFallsBackToPhpName(): void
    {
        setup:
        $fixture = new class
        {
            public string $fallbackCode;
        };
        $class = new ReflectionClass($fixture);
        $property = $class->getProperty('fallbackCode');

        when:
        $named = FieldNameResolver::resolveParameterName(new Parameter(name: 'filter[]'), $property);
        $fallback = FieldNameResolver::resolveParameterName(new Parameter(name: '[]'), $property);

        then:
        self::assertSame('filter', $named);
        self::assertSame('fallbackCode', $fallback);
    }
}
