<?php

declare(strict_types=1);

namespace Tests\Unit;

use Litalico\EgR2\Exceptions\InvalidOpenApiDefinitionException;
use Litalico\EgR2\Services\ResponseExampleGenerator;
use OpenApi\Annotations\Components;
use OpenApi\Annotations\OpenApi;
use OpenApi\Annotations\Schema;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema as SchemaAttribute;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;
use function range;

#[CoversClass(ResponseExampleGenerator::class)]
class ResponseExampleScalarChoiceTest extends TestCase
{
    #[Test]
    public function finiteIntersectionsKeepNumericTypesAndApplyStringConstraints(): void
    {
        $generator = new ResponseExampleGenerator(new OpenApi([]), [], new Randomizer(new Mt19937(0)));
        self::assertSame(4, $generator->generate(new SchemaAttribute(allOf: [
            new SchemaAttribute(type: 'number', enum: ['4', 2, 3, 3.5, 4.0, 6]),
            new Schema(['type' => 'integer', 'exclusiveMinimum' => 2, 'exclusiveMaximum' => 6, 'multipleOf' => 2]),
        ])));
        self::assertSame(0.3, $generator->generate(new SchemaAttribute(type: 'number', enum: [0.25, 0.3], allOf: [
            new Schema(['multipleOf' => 0.1]),
        ])));
        self::assertSame(4.0, $generator->generate(new SchemaAttribute(allOf: [
            new SchemaAttribute(type: 'number', enum: [4, 5]),
            new SchemaAttribute(enum: [4.0, '5']),
        ])));
        self::assertSame('a@b.co', $generator->generate(new SchemaAttribute(allOf: [
            new SchemaAttribute(type: 'string', enum: ['x@b.co', 'a@b.com', 'a12345', 'a@b.co']),
            new SchemaAttribute(format: 'email', pattern: '^a', maxLength: 6),
        ])));
    }

    #[Test]
    public function emptyEnumIntersectionRejectsGenerationUnlessOverridden(): void
    {
        $schema = new SchemaAttribute(allOf: [
            new SchemaAttribute(type: 'integer', enum: [1]),
            new SchemaAttribute(minimum: 2),
        ]);
        self::assertSame(7, (new ResponseExampleGenerator(new OpenApi([]), ['type:integer' => 7]))->generate($schema));
        $this->expectException(InvalidOpenApiDefinitionException::class);
        (new ResponseExampleGenerator(new OpenApi([]), []))->generate($schema);
    }

    #[Test]
    public function choicesRespectBothPropertySchemas(): void
    {
        $parent = [new Property(property: 'kind', type: 'string', enum: ['cat'])];
        $branch = new SchemaAttribute(properties: [new Property(property: 'kind', type: 'string')]);
        $range = new SchemaAttribute(properties: [new Property(property: 'id', type: 'integer', minimum: 3)]);
        foreach (range(0, 19) as $seed) {
            $generator = new ResponseExampleGenerator(new OpenApi([]), [], new Randomizer(new Mt19937($seed)));
            self::assertSame(['kind' => 'cat'], $generator->generate(new SchemaAttribute(properties: $parent, anyOf: [$branch])));
            self::assertSame(['id' => 3], $generator->generate(new SchemaAttribute(properties: [
                new Property(property: 'id', type: 'integer', maximum: 3),
            ], oneOf: [$range])));
        }
    }

    #[Test]
    public function referencedChoiceUsesTheCommonEnumBeforeTheDefault(): void
    {
        $document = new OpenApi(['components' => new Components(['schemas' => [
            new SchemaAttribute(schema: 'Animal', properties: [
                new Property(property: 'kind', type: 'string', enum: ['dog', 'cat'], default: 'dog'),
            ]),
        ]])]);
        $schema = new SchemaAttribute(properties: [
            new Property(property: 'kind', type: 'string', enum: ['cat', 'bird']),
        ], oneOf: [new SchemaAttribute(ref: '#/components/schemas/Animal')]);
        foreach (range(0, 19) as $seed) {
            $generator = new ResponseExampleGenerator($document, [], new Randomizer(new Mt19937($seed)));
            self::assertSame(['kind' => 'cat'], $generator->generate($schema));
        }
    }

    #[Test]
    public function conflictingChoicePropertiesRespectOverridesOrThrow(): void
    {
        $parent = new Property(property: 'kind', type: 'string', enum: ['cat']);
        $child = new Property(property: 'kind', type: 'string', enum: ['dog']);
        $schema = new SchemaAttribute(properties: [$parent], oneOf: [new SchemaAttribute(properties: [$child])]);
        $generator = new ResponseExampleGenerator(new OpenApi([]), []);
        self::assertSame(['kind' => 'rule'], (new ResponseExampleGenerator(new OpenApi([]), ['property:kind' => 'rule']))->generate($schema));
        $child->example = 'branch';
        self::assertSame(['kind' => 'branch'], $generator->generate($schema));
        $parent->example = 'parent';
        self::assertSame(['kind' => 'parent'], $generator->generate($schema));
        $this->expectException(InvalidOpenApiDefinitionException::class);
        $generator->generate(new SchemaAttribute(properties: [new Property(property: 'kind', enum: ['cat'])], anyOf: [
            new SchemaAttribute(properties: [new Property(property: 'kind', type: 'string', enum: ['dog'])]),
        ]));
    }
}
