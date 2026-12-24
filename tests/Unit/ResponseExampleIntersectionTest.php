<?php

declare(strict_types=1);

namespace Tests\Unit;

use Litalico\EgR2\Services\ResponseExampleGenerator;
use OpenApi\Annotations\OpenApi;
use OpenApi\Attributes\Schema as SchemaAttribute;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;
use function range;

#[CoversClass(ResponseExampleGenerator::class)]
class ResponseExampleIntersectionTest extends TestCase
{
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
