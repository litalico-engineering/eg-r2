<?php

declare(strict_types=1);

namespace Tests\Unit;

use Litalico\EgR2\Services\ResponseExampleGenerator;
use OpenApi\Annotations\Components;
use OpenApi\Annotations\OpenApi;
use OpenApi\Attributes\Items;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema as SchemaAttribute;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;
use function array_unique;
use function range;

#[CoversClass(ResponseExampleGenerator::class)]
class ResponseExampleIntersectionTest extends TestCase
{
    #[Test]
    public function boundedEnumsOnlySampleEligibleValues(): void
    {
        $parts = [new SchemaAttribute(type: 'integer', enum: [1, 5, 10]), new SchemaAttribute(maximum: 5)];
        foreach (range(0, 19) as $seed) {
            $generator = new ResponseExampleGenerator(new OpenApi([]), [], new Randomizer(new Mt19937($seed)));
            self::assertContains($generator->generate(new SchemaAttribute(allOf: $parts)), [1, 5]);
        }
        $this->checkDomain(new Items(allOf: $parts), [1, 5]);
    }

    #[Test]
    public function indirectCyclesUseTheTerminatingChoice(): void
    {
        $node = new SchemaAttribute(ref: '#/components/schemas/Node');
        $document = new OpenApi(['components' => new Components(['schemas' => [
            new SchemaAttribute(schema: 'Node', oneOf: [
                new SchemaAttribute(ref: '#/components/schemas/Link'),
                new SchemaAttribute(type: 'null'),
            ]),
            new SchemaAttribute(schema: 'Link', properties: [new Property(property: 'next', ref: $node->ref)]),
        ]])]);
        foreach (range(0, 99) as $seed) {
            $generator = new ResponseExampleGenerator($document, [], new Randomizer(new Mt19937($seed)));
            self::assertNull($generator->generate($node));
        }
    }

    #[Test]
    public function uniqueItemsRespectFiniteCompositions(): void
    {
        $this->checkDomain(new Items(allOf: [new SchemaAttribute(type: 'integer', minimum: 1, maximum: 2)]), [1, 2]);
    }

    #[Test]
    public function uniqueItemsRespectFiniteAlternatives(): void
    {
        $this->checkDomain(new Items(oneOf: [new SchemaAttribute(enum: [1]), new SchemaAttribute(enum: [2])]), [1, 2]);
    }

    #[Test]
    public function uniqueItemsRespectFiniteReferencesAndRules(): void
    {
        $items = new Items(ref: '#/components/schemas/Flag');
        $this->checkDomain($items, [true, false]);
        $this->checkDomain($items, ['fixed'], ['type:boolean' => 'fixed']);
    }

    private function checkDomain(Items $items, array $allowed, array $rules = []): void
    {
        $document = new OpenApi(['components' => new Components(['schemas' => [
            new SchemaAttribute(schema: 'Flag', type: 'boolean'),
        ]])]);
        foreach (range(0, 99) as $seed) {
            $generator = new ResponseExampleGenerator($document, $rules, new Randomizer(new Mt19937($seed)));
            $values = $generator->generate(new SchemaAttribute(type: 'array', uniqueItems: true, items: $items));
            self::assertNotEmpty($values);
            self::assertSame($values, array_unique($values));
            foreach ($values as $value) {
                self::assertContains($value, $allowed);
            }
        }
    }

    #[Test]
    public function nestedScalarBoundsApplyTogether(): void
    {
        foreach (range(0, 19) as $seed) {
            $generator = new ResponseExampleGenerator(new OpenApi([]), [], new Randomizer(new Mt19937($seed)));
            self::assertSame(3, $generator->generate(new SchemaAttribute(allOf: [
                new SchemaAttribute(type: 'integer', maximum: 3),
                new SchemaAttribute(allOf: [new SchemaAttribute(minimum: 3)]),
            ])));
        }
    }

    #[Test]
    public function compatibleScalarBranchesIntersect(): void
    {
        $generator = new ResponseExampleGenerator(new OpenApi([]), []);
        self::assertSame(3, $generator->generate(new SchemaAttribute(allOf: [
            new SchemaAttribute(type: 'number', minimum: 2, exclusiveMinimum: true),
            new SchemaAttribute(type: 'integer', minimum: 3, maximum: 3),
        ])));
    }

    #[Test]
    public function overlappingScalarEnumsIntersect(): void
    {
        $generator = new ResponseExampleGenerator(new OpenApi([]), []);
        self::assertSame('b', $generator->generate(new SchemaAttribute(allOf: [
            new SchemaAttribute(type: 'string', enum: ['a', 'b']),
            new SchemaAttribute(enum: ['b', 'c']),
        ])));
    }
}
