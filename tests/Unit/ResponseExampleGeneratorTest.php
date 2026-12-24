<?php

declare(strict_types=1);

namespace Tests\Unit;

use Closure;
use DateTimeImmutable;
use JsonException;
use Litalico\EgR2\Exceptions\InvalidOpenApiDefinitionException;
use Litalico\EgR2\Services\ResponseExampleGenerator;
use OpenApi\Annotations\OpenApi;
use OpenApi\Annotations\Schema;
use OpenApi\Attributes\AdditionalProperties;
use OpenApi\Attributes\Items;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema as SchemaAttribute;
use OpenApi\Generator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Fixtures\Responses\AdminResponse;
use Tests\Fixtures\Responses\DeclaredEnum;
use Tests\Fixtures\Responses\FacilityResponse;
use Tests\Fixtures\Responses\OwnerResponse;
use Tests\Fixtures\Responses\RecursiveResponse;
use Tests\Fixtures\Responses\TwoSchemas;
use Tests\TestCase;
use function array_fill;
use function array_unique;
use function count;
use function filter_var;
use function json_encode;
use function preg_quote;
use function range;
use function strlen;

#[CoversClass(ResponseExampleGenerator::class)]
class ResponseExampleGeneratorTest extends TestCase
{
    private static OpenApi $openApi;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $openApi = (new Generator(new NullLogger()))->generate([__DIR__ . '/../Fixtures/Responses'], validate: false);
        self::assertInstanceOf(OpenApi::class, $openApi);
        self::$openApi = $openApi;
    }

    #[Test]
    public function classLookupSupportsEnumsAndNamedSchemas(): void
    {
        $generator = new ResponseExampleGenerator(self::$openApi, []);
        self::assertSame('active', $generator->generateForClass(DeclaredEnum::class));
        self::assertSame('a', $generator->generateForClass(TwoSchemas::class, 'TwoA'));
        self::assertSame('b', $generator->generateForClass(TwoSchemas::class, 'TwoB'));

        $this->expectException(InvalidOpenApiDefinitionException::class);
        $generator->generateForClass(TwoSchemas::class);
    }

    #[Test]
    public function unconstrainedArraysAndScalarIntersections(): void
    {
        $generator = new ResponseExampleGenerator(self::$openApi, []);
        self::assertSame([], $generator->generate(new SchemaAttribute(type: 'array')));
        self::assertCount(2, $generator->generate(new SchemaAttribute(type: 'array', minItems: 2)));
        self::assertSame(['plan' => 'a'], $generator->generate(new SchemaAttribute(properties: [
            new Property(property: 'plan', nullable: true, allOf: [new SchemaAttribute(ref: '#/components/schemas/TwoA')]),
        ])));
        self::assertSame(3, $generator->generate(new SchemaAttribute(allOf: [
            new SchemaAttribute(type: 'integer', minimum: 3),
            new SchemaAttribute(type: 'integer', maximum: 3),
        ])));
        $this->expectException(InvalidOpenApiDefinitionException::class);
        $generator->generate(new SchemaAttribute(allOf: [new SchemaAttribute(type: 'string'), new SchemaAttribute(type: 'integer')]));
    }

    #[Test]
    public function uniqueArraysNeverOutgrowTheirFiniteDomain(): void
    {
        foreach ([
            [new Items(enum: ['a', 'b', 'a']), ['a', 'b']],
            [new Items(type: 'boolean'), [false, true]],
            [new Items(type: 'integer', minimum: 1, maximum: 2), [1, 2]],
            [new Items(type: 'integer', minimum: PHP_INT_MAX), [PHP_INT_MAX]],
        ] as list($items, $allowed)) {
            for ($seed = 0; $seed < 100; ++$seed) {
                $generator = new ResponseExampleGenerator(self::$openApi, [], new Randomizer(new Mt19937($seed)));
                $values = $generator->generate(new SchemaAttribute(type: 'array', uniqueItems: true, items: $items));
                self::assertNotEmpty($values);
                self::assertSame($values, array_unique($values));
                foreach ($values as $value) {
                    self::assertContains($value, $allowed);
                }
            }
        }

        $generator = new ResponseExampleGenerator(self::$openApi, ['type:boolean' => 'fixed']);
        self::assertSame(['override'], $generator->generate(new SchemaAttribute(type: 'array', uniqueItems: true, items: new Items(type: 'boolean', example: 'override'))));
        $this->expectException(InvalidOpenApiDefinitionException::class);
        $generator->generate(new SchemaAttribute(type: 'array', uniqueItems: true, items: new Items(type: 'integer', minimum: 1, maximum: 2), minItems: 3));
    }

    #[Test]
    public function composedCyclesTerminateForEverySeed(): void
    {
        for ($seed = 0; $seed < 100; ++$seed) {
            $generator = new ResponseExampleGenerator(self::$openApi, [], new Randomizer(new Mt19937($seed)));
            $node = $generator->generateForClass(RecursiveResponse::class);
            $leaf = ['parent' => null, 'next' => null, 'children' => []];
            self::assertSame($leaf, $node['parent']);
            self::assertContains($node['next'], [null, $leaf]);
            self::assertNotEmpty($node['children']);
            self::assertSame(array_fill(0, count($node['children']), $leaf), $node['children']);
        }
    }

    #[Test]
    public function formattedStringsAlsoMatchTheirPattern(): void
    {
        $generator = new ResponseExampleGenerator(self::$openApi, [], new Randomizer(new Mt19937(42)));
        $email = $generator->generate(new SchemaAttribute(type: 'string', format: 'email', pattern: '^[a-z]{3}@b\.co$'));
        self::assertMatchesRegularExpression('/^[a-z]{3}@b\.co$/', $email);
        self::assertNotFalse(filter_var($email, FILTER_VALIDATE_EMAIL));
        $broad = $generator->generate(new SchemaAttribute(type: 'string', format: 'email', pattern: '^.+$'));
        self::assertNotFalse(filter_var($broad, FILTER_VALIDATE_EMAIL));
        self::assertSame('fixed', $generator->generate(new SchemaAttribute(type: 'string', format: 'email', pattern: '^[a-z]{3}$', example: 'fixed')));
    }

    #[Test]
    public function refsCompositionAndCyclesResolveAgainstTheScannedDocument(): void
    {
        $example = (new ResponseExampleGenerator(self::$openApi, []))->generateForClass(FacilityResponse::class);

        self::assertSame(['id', 'status', 'name', 'owner', 'contacts', 'kind', 'parent', 'children'], array_keys($example));
        self::assertGreaterThanOrEqual(1, $example['id']);
        self::assertLessThanOrEqual(10, $example['id']);
        self::assertContains($example['status'], ['open', 'closed']);
        self::assertSame('Central', $example['name']);
        self::assertSame(['name', 'email', 'uuid', 'birthday', 'createdAt', 'code', 'score', 'active', 'plan'], array_keys($example['owner']));
        self::assertGreaterThanOrEqual(1, count($example['contacts']));
        self::assertLessThanOrEqual(3, count($example['contacts']));
        self::assertSame(array_keys($example['owner']), array_keys($example['contacts'][0]));
        self::assertContains($example['kind'], [7, 'branch']);
        // A recursive nullable $ref becomes null once the cycle repeats; a recursive array becomes empty.
        self::assertNull($example['parent']['parent']);
        self::assertSame([], $example['parent']['children']);
        foreach ($example['children'] as $child) {
            self::assertSame([], $child['children']);
        }
    }

    #[Test]
    public function scalarFormatsAndConstraintsProduceValidValues(): void
    {
        $example = (new ResponseExampleGenerator(self::$openApi, []))->generateForClass(OwnerResponse::class);

        self::assertGreaterThanOrEqual(3, strlen($example['name']));
        self::assertLessThanOrEqual(5, strlen($example['name']));
        self::assertNotFalse(filter_var($example['email'], FILTER_VALIDATE_EMAIL));
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $example['uuid']);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $example['birthday']);
        self::assertNotFalse($date);
        self::assertSame($example['birthday'], $date->format('Y-m-d'));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $example['createdAt']);
        self::assertMatchesRegularExpression('/^[a-c]{2}_\d+$/', $example['code']);
        self::assertGreaterThanOrEqual(6, strlen($example['code']));
        self::assertLessThanOrEqual(8, strlen($example['code']));
        self::assertGreaterThan(1.5, $example['score']);
        self::assertLessThan(3.5, $example['score']);
        self::assertIsBool($example['active']);
        self::assertSame('free', $example['plan']);
    }

    /**
     * @return iterable<string, array{int, int|null}>
     */
    public static function emailLengthBounds(): iterable
    {
        yield 'five characters' => [5, 5];
        yield 'short domain' => [1, 6];
        yield 'eight characters' => [8, 8];
        yield 'twelve characters' => [12, 12];
        yield 'shortest example.com address' => [13, 13];
        yield 'exact length' => [15, 15];
        yield 'long exact length' => [30, 30];
        yield 'minimum below the domain length' => [1, 19];
        yield 'no maximum' => [25, null];
    }

    /**
     * @param int $minLength
     * @param int|null $maxLength
     */
    #[Test]
    #[DataProvider('emailLengthBounds')]
    public function emailExamplesFitLengthBoundsThatAllowAValidAddress(int $minLength, ?int $maxLength): void
    {
        $email = (new ResponseExampleGenerator(self::$openApi, []))->generate(new SchemaAttribute(type: 'string', format: 'email', minLength: $minLength, maxLength: $maxLength));

        self::assertIsString($email);
        self::assertNotFalse(filter_var($email, FILTER_VALIDATE_EMAIL), $email);
        if ($maxLength === null || $maxLength >= 13) {
            self::assertStringEndsWith('@example.com', $email);
        }
        self::assertGreaterThanOrEqual($minLength, strlen($email));
        self::assertLessThanOrEqual($maxLength ?? PHP_INT_MAX, strlen($email));
    }

    #[Test]
    public function allOfMergesBranchesAndAnyOfPicksOneBranch(): void
    {
        $example = (new ResponseExampleGenerator(self::$openApi, []))->generateForClass(AdminResponse::class);

        self::assertSame(['name', 'email', 'uuid', 'birthday', 'createdAt', 'code', 'score', 'active', 'plan', 'role', 'permissions'], array_keys($example));
        self::assertSame('admin', $example['role']);
        self::assertCount(2, $example['permissions']);
        foreach ($example['permissions'] as $permission) {
            self::assertContains($permission, ['read', 'write']);
        }
    }

    #[Test]
    public function valuesAreRandomPerCallAndReproducibleWithASeededRandomizer(): void
    {
        $generator = new ResponseExampleGenerator(self::$openApi, []);
        $uuids = [];
        for ($index = 0; $index < 20; ++$index) {
            $uuids[] = $generator->generateForClass(OwnerResponse::class)['uuid'];
        }
        self::assertGreaterThan(1, count(array_unique($uuids)));

        $first = (new ResponseExampleGenerator(self::$openApi, [], new Randomizer(new Mt19937(39))))->generateForClass(FacilityResponse::class);
        $second = (new ResponseExampleGenerator(self::$openApi, [], new Randomizer(new Mt19937(39))))->generateForClass(FacilityResponse::class);
        self::assertSame($first, $second);
    }

    #[Test]
    public function customRulesMatchPropertyThenFormatThenTypeAndFallBackToConfig(): void
    {
        $generator = new ResponseExampleGenerator(self::$openApi, [
            'property:uuid' => 'fixed-uuid',
            'property:score' => null,
            'format:email' => static fn (Schema $schema, string $path): string => $path . '@rule.test',
            'type:boolean' => ResponseExampleFalseRule::class,
            'type:string' => 'type rule must lose to the more specific keys',
        ]);
        $example = $generator->generateForClass(OwnerResponse::class);

        self::assertSame('fixed-uuid', $example['uuid']);
        self::assertArrayHasKey('score', $example);
        self::assertNull($example['score']);
        self::assertSame('$.email@rule.test', $example['email']);
        self::assertFalse($example['active']);
        self::assertSame('type rule must lose to the more specific keys', $example['name']);
        // An explicit example still wins over a rule; enum and default lose to it.
        self::assertSame('type rule must lose to the more specific keys', $example['plan']);
        self::assertSame('Central', $generator->generateForClass(FacilityResponse::class)['name']);

        config()->set('eg_r2.response_example.rules', ['property:id' => 99]);
        self::assertSame(99, (new ResponseExampleGenerator(self::$openApi))->generateForClass(FacilityResponse::class)['id']);
    }

    /**
     * @return iterable<string, array{Schema, string}>
     */
    public static function objectSchemasWithoutProperties(): iterable
    {
        yield 'empty schema' => [new SchemaAttribute(), '{}'];
        yield 'description only' => [new SchemaAttribute(description: 'x'), '{}'];
        yield 'constraint only branch' => [new SchemaAttribute(allOf: [
            new SchemaAttribute(properties: [new Property(property: 'a', example: 1)]),
            new SchemaAttribute(required: ['a']),
        ]), '{"a":1}'];
        yield 'numeric key' => [new SchemaAttribute(properties: [new Property(property: '0', example: 'zero')]), '{"0":"zero"}'];
        yield 'numeric allOf' => [new SchemaAttribute(allOf: [
            new SchemaAttribute(properties: [new Property(property: '0', example: 'zero')]),
            new SchemaAttribute(properties: [new Property(property: '1', example: 'one')]),
        ]), '{"0":"zero","1":"one"}'];
        yield 'referenced writeOnly' => [new SchemaAttribute(properties: [
            new Property(property: 'ref', ref: '#/components/schemas/Secret'),
            new Property(property: 'visible', example: true),
        ]), '{"visible":true}'];
        yield 'bare object' => [new SchemaAttribute(type: 'object'), '{}'];
        yield 'additionalProperties map' => [new SchemaAttribute(type: 'object', additionalProperties: new AdditionalProperties(type: 'string')), '{}'];
        yield 'only writeOnly properties' => [new SchemaAttribute(properties: [new Property(property: 'secret', type: 'string', writeOnly: true)]), '{}'];
        yield 'allOf with an empty branch' => [new SchemaAttribute(allOf: [
            new SchemaAttribute(type: 'object'),
            new SchemaAttribute(properties: [new Property(property: 'a', type: 'integer', example: 1)]),
        ]), '{"a":1}'];
    }

    /**
     * @param Schema $schema
     * @param string $json
     * @throws JsonException
     */
    #[Test]
    #[DataProvider('objectSchemasWithoutProperties')]
    public function objectsWithoutPropertiesEncodeAsJsonObjects(Schema $schema, string $json): void
    {
        self::assertSame($json, json_encode((new ResponseExampleGenerator(self::$openApi, []))->generate($schema), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function arrayCountsHonorMaxItemsAndUniqueItems(): void
    {
        $generator = new ResponseExampleGenerator(self::$openApi, []);

        self::assertSame([], $generator->generate(new SchemaAttribute(type: 'array', maxItems: 0, items: new Items(type: 'string'))));

        $unique = new SchemaAttribute(type: 'array', minItems: 3, maxItems: 3, uniqueItems: true, items: new Items(type: 'string', enum: ['a', 'b', 'c']));
        for ($index = 0; $index < 20; ++$index) {
            $values = $generator->generate($unique);
            self::assertCount(3, $values);
            self::assertSame($values, array_unique($values));
        }
    }

    /**
     * @return iterable<string, array{Schema, int}>
     */
    public static function exactIntegerBounds(): iterable
    {
        yield 'only lower limit' => [new SchemaAttribute(type: 'integer', minimum: PHP_INT_MAX), PHP_INT_MAX];
        yield 'only upper limit' => [new SchemaAttribute(type: 'integer', maximum: PHP_INT_MIN), PHP_INT_MIN];
        yield 'fractional boolean minimum' => [new SchemaAttribute(type: 'integer', minimum: 2.5, exclusiveMinimum: true, maximum: 3.5), 3];
        yield 'fractional boolean maximum' => [new SchemaAttribute(type: 'integer', minimum: -3.5, maximum: -2.5, exclusiveMaximum: true), -3];
        yield 'PHP_INT_MAX' => [new SchemaAttribute(type: 'integer', maximum: PHP_INT_MAX, minimum: PHP_INT_MAX), PHP_INT_MAX];
        yield 'PHP_INT_MIN' => [new SchemaAttribute(type: 'integer', maximum: PHP_INT_MIN, minimum: PHP_INT_MIN), PHP_INT_MIN];
        // OAS 3.1 numeric exclusive bounds on integers round inward.
        yield 'fractional exclusive bounds' => [new SchemaAttribute(type: 'integer', exclusiveMaximum: 9, exclusiveMinimum: 7.5), 8];
    }

    /**
     * @param Schema $schema
     * @param int $expected
     */
    #[Test]
    #[DataProvider('exactIntegerBounds')]
    public function integerBoundsKeepInt64Precision(Schema $schema, int $expected): void
    {
        self::assertSame($expected, (new ResponseExampleGenerator(self::$openApi, []))->generate($schema));
    }

    #[Test]
    public function integersAcrossTheFullInt64RangeStayIntegers(): void
    {
        $value = (new ResponseExampleGenerator(self::$openApi, []))->generate(new SchemaAttribute(type: 'integer', minimum: 0, maximum: PHP_INT_MAX));

        self::assertIsInt($value);
        self::assertGreaterThanOrEqual(0, $value);
    }

    /**
     * The attribute constructor has no multipleOf argument; the annotation form accepts every property.
     *
     * @return iterable<string, array{Schema, list<int|float>}>
     */
    public static function multipleOfSchemas(): iterable
    {
        yield 'integer' => [new Schema(['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'multipleOf' => 10]), range(10, 100, 10)];
        yield 'number' => [new Schema(['type' => 'number', 'minimum' => 0.5, 'maximum' => 0.75, 'multipleOf' => 0.25]), [0.5, 0.75]];
    }

    /**
     * @param Schema $schema
     * @param list<int|float> $allowed
     */
    #[Test]
    #[DataProvider('multipleOfSchemas')]
    public function numbersHonorMultipleOf(Schema $schema, array $allowed): void
    {
        $generator = new ResponseExampleGenerator(self::$openApi, []);
        for ($index = 0; $index < 20; ++$index) {
            self::assertContains($generator->generate($schema), $allowed);
        }
    }

    /**
     * @return iterable<string, array{string, int|null, int|null}>
     */
    public static function supportedPatterns(): iterable
    {
        yield 'unbounded quantifier fills an exact length' => ['^[a-z]+$', 20, 20];
        yield 'open range' => ['^\d{3,}$', 10, null];
        yield 'optional and star' => ['^a?b*c$', null, null];
        yield 'escaped literal and word class' => ['^\w{2}\.[A-F0-9-]{1,4}$', null, 6];
        yield 'literal dollar' => ['^price\$', 6, 6];
        yield 'unanchored' => ['x[0-9]', null, null];
    }

    /**
     * @param string $pattern
     * @param int|null $minLength
     * @param int|null $maxLength
     */
    #[Test]
    #[DataProvider('supportedPatterns')]
    public function patternsGenerateMatchingStringsWithinLengthBounds(string $pattern, ?int $minLength, ?int $maxLength): void
    {
        $generator = new ResponseExampleGenerator(self::$openApi, []);
        for ($index = 0; $index < 20; ++$index) {
            $value = $generator->generate(new SchemaAttribute(type: 'string', pattern: $pattern, minLength: $minLength, maxLength: $maxLength));
            self::assertMatchesRegularExpression('~' . $pattern . '~', $value);
            self::assertGreaterThanOrEqual($minLength ?? 0, strlen($value));
            self::assertLessThanOrEqual($maxLength ?? PHP_INT_MAX, strlen($value));
        }
    }

    /**
     * @return iterable<string, array{Closure(ResponseExampleGenerator): mixed, string}>
     */
    public static function invalidDefinitions(): iterable
    {
        $string = static fn (string $pattern, ?int $minLength = null, ?int $maxLength = null): Closure => static fn (ResponseExampleGenerator $generator): mixed => $generator->generate(new SchemaAttribute(type: 'string', pattern: $pattern, minLength: $minLength, maxLength: $maxLength));

        yield 'unrepresentable example size' => [
            static fn (ResponseExampleGenerator $generator): mixed => $generator->generate(new SchemaAttribute(type: 'array', minItems: PHP_INT_MAX)),
            '$: Array minimum exceeds the example size limit.',
        ];
        yield 'minItems above maxItems' => [
            static fn (ResponseExampleGenerator $generator): mixed => $generator->generate(new SchemaAttribute(properties: [
                new Property(property: 'items', type: 'array', minItems: 3, maxItems: 1, items: new Items(type: 'string')),
            ])),
            '$.items: Array minItems is greater than maxItems.',
        ];
        yield 'missing $ref' => [
            static fn (ResponseExampleGenerator $generator): mixed => $generator->generate(new SchemaAttribute(ref: '#/components/schemas/Missing')),
            '$: $ref "#/components/schemas/Missing" not found',
        ];
        yield 'class without a component schema' => [
            static fn (ResponseExampleGenerator $generator): mixed => $generator->generateForClass(self::class),
            '$: No component schema is declared on class "Tests\Unit\ResponseExampleGeneratorTest".',
        ];
        yield 'non-invokable rule class' => [
            static fn (): mixed => (new ResponseExampleGenerator(self::$openApi, ['type:string' => ResponseExampleNotInvokable::class]))->generate(new SchemaAttribute(type: 'string')),
            '$: Rule class "Tests\Unit\ResponseExampleNotInvokable" is not invokable.',
        ];
        yield 'impossible email pattern' => [
            static fn (ResponseExampleGenerator $generator): mixed => $generator->generate(new SchemaAttribute(type: 'string', format: 'email', pattern: '^[a-z]{3}$')),
            '$: String constraints cannot be satisfied for format "email".',
        ];
        yield 'invalid calendar date' => [
            static fn (ResponseExampleGenerator $generator): mixed => $generator->generate(new SchemaAttribute(type: 'string', format: 'date', pattern: '^2025-02-30$')),
            '$: String constraints cannot be satisfied for format "date".',
        ];
        yield 'email too short for the domain' => [
            static fn (ResponseExampleGenerator $generator): mixed => $generator->generate(new SchemaAttribute(type: 'string', format: 'email', maxLength: 3)),
            '$: String constraints cannot be satisfied for format "email".',
        ];
        yield 'allOf with an array branch' => [
            static fn (ResponseExampleGenerator $generator): mixed => $generator->generate(new SchemaAttribute(allOf: [new SchemaAttribute(type: 'array', items: new Items(type: 'string'))])),
            '$: allOf branches must generate objects.',
        ];
        yield 'uniqueItems with too few distinct items' => [
            static fn (ResponseExampleGenerator $generator): mixed => $generator->generate(new SchemaAttribute(type: 'array', minItems: 2, uniqueItems: true, items: new Items(type: 'string', enum: ['only']))),
            '$: uniqueItems cannot be satisfied with the item schema.',
        ];
        yield 'integer bound beyond int64' => [
            static fn (ResponseExampleGenerator $generator): mixed => $generator->generate(new SchemaAttribute(type: 'integer', minimum: 9.3e18)),
            '$: Integer bound 9.3E+18 exceeds the supported range.',
        ];
        yield 'exclusive minimum at PHP_INT_MAX' => [
            static fn (ResponseExampleGenerator $generator): mixed => $generator->generate(new SchemaAttribute(type: 'integer', minimum: PHP_INT_MAX, exclusiveMinimum: true)),
            '$: Numeric bounds contain no integer value.',
        ];
        yield 'no multiple within bounds' => [
            static fn (ResponseExampleGenerator $generator): mixed => $generator->generate(new Schema(['type' => 'integer', 'minimum' => 11, 'maximum' => 19, 'multipleOf' => 10])),
            '$: Numeric bounds contain no multiple of 10.',
        ];
        yield 'pattern with a group' => [$string('^(ab)+$'), '$: Pattern "^(ab)+$" uses unsupported syntax.'];
        yield 'pattern with a negated class' => [$string('^[^a]$'), '$: Negated character classes are not supported for example generation.'];
        yield 'non-ASCII pattern' => [$string('^[ぁ-ん]+$'), '$: Pattern "^[ぁ-ん]+$" uses unsupported syntax: only ASCII patterns are supported.'];
        yield 'oversized pattern' => [$string('^a{999999999}$'), '$: Pattern "^a{999999999}$" cannot satisfy maxLength.'];
        yield 'pattern shorter than minLength' => [$string('^[a-z]{2}$', 3), '$: Pattern "^[a-z]{2}$" cannot satisfy minLength.'];
        yield 'pattern longer than maxLength' => [$string('^[a-z]{3}$', null, 2), '$: Pattern "^[a-z]{3}$" cannot satisfy maxLength.'];
    }

    /**
     * @param Closure(ResponseExampleGenerator): mixed $generate
     * @param string $message
     * @throws JsonException
     */
    #[Test]
    #[DataProvider('invalidDefinitions')]
    public function invalidDefinitionsAreReportedWithTheirPath(Closure $generate, string $message): void
    {
        $this->expectException(InvalidOpenApiDefinitionException::class);
        // expectExceptionMessage() is deprecated in PHPUnit 13 and expectExceptionMessageIs() is missing from 11/12.
        $this->expectExceptionMessageMatches('/^' . preg_quote(json_encode([$message], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), '/') . '$/');

        $generate(new ResponseExampleGenerator(self::$openApi, []));
    }
}

final class ResponseExampleFalseRule
{
    public function __invoke(): bool
    {
        return false;
    }
}

final class ResponseExampleNotInvokable
{
}
