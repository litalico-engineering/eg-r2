<?php

declare(strict_types=1);

namespace Tests\Unit;

use Litalico\EgR2\Exceptions\InvalidOpenApiDefinitionException;
use Litalico\EgR2\Services\ResponseExampleGenerator;
use OpenApi\Annotations\Components;
use OpenApi\Annotations\OpenApi;
use OpenApi\Attributes\Discriminator;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

#[CoversClass(ResponseExampleGenerator::class)]
class ResponseExampleCompositionTest extends TestCase
{
    #[Test]
    public function alternativesKeepSiblingProperties(): void
    {
        $generator = new ResponseExampleGenerator(new OpenApi([]), []);
        $properties = [new Property(property: 'id', example: 1)];
        $branches = [new Schema(properties: [new Property(property: 'x', example: 2)])];
        self::assertSame(['x' => 2, 'id' => 1], $generator->generate(new Schema(type: 'object', properties: $properties, oneOf: $branches)));
        self::assertSame(['x' => 2, 'id' => 1], $generator->generate(new Schema(type: 'object', properties: $properties, anyOf: $branches)));

        $this->expectException(InvalidOpenApiDefinitionException::class);
        $generator->generate(new Schema(type: 'object', properties: $properties, oneOf: [new Schema(type: 'string')]));
    }

    #[Test]
    public function discriminatorMatchesTheChosenBranchAndKeepsParentFields(): void
    {
        $document = new OpenApi(['components' => new Components(['schemas' => [
            new Schema(schema: 'Cat', properties: [new Property(property: 'petType', type: 'string'), new Property(property: 'meow', example: true)]),
            new Schema(schema: 'Dog', properties: [new Property(property: 'petType', type: 'string'), new Property(property: 'bark', example: true)]),
        ]])]);
        $branches = [new Schema(ref: '#/components/schemas/Cat'), new Schema(ref: '#/components/schemas/Dog')];
        $id = new Property(property: 'id', example: 1);
        $pet = new Schema(type: 'object', properties: [$id], oneOf: $branches, discriminator: new Discriminator(propertyName: 'petType', mapping: [
            'cat' => '#/components/schemas/Cat',
            'dog' => '#/components/schemas/Dog',
        ]));
        $allowed = [['petType' => 'cat', 'meow' => true, 'id' => 1], ['petType' => 'dog', 'bark' => true, 'id' => 1]];
        $seen = [];
        for ($seed = 0; $seed < 100; ++$seed) {
            $generator = new ResponseExampleGenerator($document, [], new Randomizer(new Mt19937($seed)));
            $value = $generator->generate($pet);
            self::assertContains($value, $allowed);
            $seen[$value['petType']] = true;
        }
        self::assertCount(2, $seen);
        $implicit = new Schema(anyOf: [$branches[0]], discriminator: new Discriminator(propertyName: 'petType'));
        self::assertSame('Cat', (new ResponseExampleGenerator($document, []))->generate($implicit)['petType']);
        $custom = new ResponseExampleGenerator($document, ['property:petType' => 'custom']);
        self::assertSame('custom', $custom->generate($implicit)['petType']);
    }
}
