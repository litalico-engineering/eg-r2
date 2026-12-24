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
use function filter_var;

#[CoversClass(ResponseExampleGenerator::class)]
class ResponseExampleCompositionTest extends TestCase
{
    #[Test]
    public function typicalEmailPatternWorksWithWideLengthBounds(): void
    {
        $pattern = '^[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}$';
        $schema = new Schema(type: 'string', format: 'email', maxLength: 255, pattern: $pattern);
        for ($seed = 0; $seed < 100; ++$seed) {
            $generator = new ResponseExampleGenerator(new OpenApi([]), [], new Randomizer(new Mt19937($seed)));
            $email = $generator->generate($schema);
            self::assertNotFalse(filter_var($email, FILTER_VALIDATE_EMAIL));
            self::assertMatchesRegularExpression('/' . $pattern . '/', $email);
        }
    }

    #[Test]
    public function discriminatorAllowsNull(): void
    {
        $schema = new Schema(oneOf: [new Schema(type: 'null')], discriminator: new Discriminator(propertyName: 'kind'));
        self::assertNull((new ResponseExampleGenerator(new OpenApi([]), []))->generate($schema));
    }

    #[Test]
    public function discriminatorLeavesInlineTagsAlone(): void
    {
        $branch = new Schema(properties: [new Property(property: 'kind', type: 'string', enum: ['cat'])]);
        $schema = new Schema(oneOf: [$branch], discriminator: new Discriminator(propertyName: 'kind'));
        self::assertSame(['kind' => 'cat'], (new ResponseExampleGenerator(new OpenApi([]), []))->generate($schema));
    }

    #[Test]
    public function siblingDoesNotEraseBranchConstraint(): void
    {
        $branch = new Schema(properties: [new Property(property: 'kind', type: 'string', enum: ['cat'])]);
        $schema = new Schema(properties: [new Property(property: 'kind', type: 'string')], anyOf: [$branch]);
        for ($seed = 0; $seed < 20; ++$seed) {
            $generator = new ResponseExampleGenerator(new OpenApi([]), [], new Randomizer(new Mt19937($seed)));
            self::assertSame(['kind' => 'cat'], $generator->generate($schema));
        }
    }

    #[Test]
    public function exampleShieldsMissingReference(): void
    {
        $schema = new Schema(properties: [new Property(property: 'a', ref: '#/components/schemas/Missing', example: 7)]);
        self::assertSame(['a' => 7], (new ResponseExampleGenerator(new OpenApi([]), []))->generate($schema));
    }

    #[Test]
    public function propertyRuleShieldsMissingReference(): void
    {
        $schema = new Schema(properties: [new Property(property: 'a', ref: '#/components/schemas/Missing')]);
        self::assertSame(['a' => 7], (new ResponseExampleGenerator(new OpenApi([]), ['property:a' => 7]))->generate($schema));
    }

    #[Test]
    public function allOfOmitsWriteOnlyValuesEvenWithOverrides(): void
    {
        $document = new OpenApi(['components' => new Components(['schemas' => [
            new Schema(schema: 'Secret', type: 'string', writeOnly: true),
        ]])]);
        $schema = new Schema(properties: [
            new Property(property: 'public', example: 1),
            new Property(property: 'secret', allOf: [new Schema(ref: '#/components/schemas/Secret')]),
            new Property(property: 'overridden', ref: '#/components/schemas/Secret', example: 'secret'),
        ]);
        self::assertSame(['public' => 1], (new ResponseExampleGenerator($document, []))->generate($schema));
    }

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
