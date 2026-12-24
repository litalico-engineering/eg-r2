<?php
declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Litalico\EgR2\Exceptions\InvalidOpenApiDefinitionException;
use Litalico\EgR2\Http\Requests\RequestRuleGeneratorTrait;
use Litalico\EgR2\Rules\Integer;
use Litalico\EgR2\Services\FieldNameResolver;
use OpenApi\Annotations\Schema;
use OpenApi\Attributes\Items;
use OpenApi\Attributes\Parameter;
use OpenApi\Attributes\Property;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionException;
use Tests\Fixtures\Attributes\ExtendedProperty;
use Tests\FullAccessWrapper;
use Tests\TestCase;

/**
 * Testing of Validation Rule Generation Trait
 */
#[CoversTrait(RequestRuleGeneratorTrait::class)]
#[CoversClass(FieldNameResolver::class)]
#[CoversClass(Integer::class)]
class RequestRuleGeneratorTraitTest extends TestCase
{
    #[Test]
    public function duplicateInputNamesAreRejected(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(property: 'code', title: 'Label', type: 'string')]
            public string $displayCode;

            #[Parameter(name: 'code', in: 'query', required: true)]
            #[\OpenApi\Attributes\Schema(type: 'string', maxLength: 3)]
            public string $queryCode;
        };

        when:
        $messages = $this->captureInvalidDefinitionMessages($request);

        then:
        self::assertSame(['code: Duplicate field definition.'], $messages);
    }

    #[Test]
    public function duplicateInlineObjectFieldsAreRejected(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property('parent', properties: [
                new Property(property: 'code', title: 'Label', type: 'string'),
                new Property(property: 'code', type: 'string', maxLength: 3),
            ], type: 'object', required: ['code'])]
            public array $parent;
        };

        when:
        $messages = $this->captureInvalidDefinitionMessages($request);

        then:
        self::assertSame(['parent.code: Duplicate field definition.'], $messages);
    }

    #[Test]
    public function duplicateInlineArrayItemFieldsAreRejected(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property('parent', type: 'array', items: new Items(required: ['code'], properties: [
                new Property(property: 'code', title: 'Label', type: 'string'),
                new Property(property: 'code', type: 'string', maxLength: 3),
            ], type: 'object'))]
            public array $parent;
        };

        when:
        $messages = $this->captureInvalidDefinitionMessages($request);

        then:
        self::assertSame(['parent.*.code: Duplicate field definition.'], $messages);
    }

    #[Test]
    public function unnamedInlineObjectPropertyIsRejectedInsteadOfUsingUndefinedSentinel(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property('parent', required: ['code'], properties: [
                new Property(title: 'code', type: 'string', maxLength: 3),
            ], type: 'object')]
            public array $parent;
        };

        when:
        $messages = $this->captureInvalidDefinitionMessages($request);

        then:
        self::assertSame(['parent: Inline property name is required.'], $messages);
    }

    #[Test]
    public function emptyInlineArrayItemPropertyIsRejected(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property('parent', type: 'array', items: new Items(properties: [
                new Property(property: '', type: 'string', maxLength: 3),
            ], type: 'object'))]
            public array $parent;
        };

        when:
        $messages = $this->captureInvalidDefinitionMessages($request);

        then:
        self::assertSame(['parent.*: Inline property name is required.'], $messages);
    }

    #[Test]
    public function nonPropertyInlineObjectSchemaIsRejectedInsteadOfUsingTitle(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property('parent', properties: [
                new \OpenApi\Attributes\Schema(title: 'sneaky', type: 'string'),
            ], type: 'object')]
            public array $parent;
        };

        when:
        $messages = $this->captureInvalidDefinitionMessages($request);

        then:
        self::assertSame(['parent: Inline property name is required.'], $messages);
    }

    #[Test]
    public function duplicateSchemasOnSamePhpPropertyAreRejected(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[\OpenApi\Attributes\Schema(type: 'string', minLength: 2)]
            #[\OpenApi\Attributes\Schema(type: 'string', maxLength: 3)]
            public string $code;
        };

        when:
        $messages = $this->captureInvalidDefinitionMessages($request);

        then:
        self::assertSame(['code: Duplicate field definition.'], $messages);
    }

    #[Test]
    public function propertyAndSchemaWithSameGeneratedKeyOnSamePhpPropertyAreRejected(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(property: 'code', type: 'string')]
            #[\OpenApi\Attributes\Schema(type: 'string', maxLength: 3)]
            public string $code;
        };

        when:
        $messages = $this->captureInvalidDefinitionMessages($request);

        then:
        self::assertSame(['code: Duplicate field definition.'], $messages);
    }

    #[Test]
    public function propertyAndSchemaWithDistinctGeneratedKeysOnSamePhpPropertyAreBothKept(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(property: 'body_code', type: 'string')]
            #[Parameter(name: 'query_code', in: 'query', required: true)]
            #[\OpenApi\Attributes\Schema(type: 'string', maxLength: 3)]
            public string $phpCode;
        };

        when:
        $rules = $request->rules();

        then:
        self::assertSame([
            'body_code' => ['string'],
            'query_code' => ['required', 'string', 'max:3'],
        ], $rules);
    }

    #[Test]
    public function duplicateParametersWithSameResolvedKeyOnSchemaPropertyAreRejected(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Parameter(name: 'code', in: 'query', required: true)]
            #[Parameter(name: '', in: 'header')]
            #[\OpenApi\Attributes\Schema(type: 'string', maxLength: 3)]
            public string $code;
        };

        when:
        $messages = $this->captureInvalidDefinitionMessages($request);

        then:
        self::assertSame(['code: Duplicate field definition.'], $messages);
    }

    #[Test]
    public function duplicateDefinitionsOnNestedSchemaClassPropertyAreRejected(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(property: 'parent')]
            public DuplicateNestedFieldObject $nested;
        };

        when:
        $messages = $this->captureInvalidDefinitionMessages($request);

        then:
        self::assertSame(['parent.code: Duplicate field definition.'], $messages);
    }

    /**
     * @return list<string>
     */
    private function captureInvalidDefinitionMessages(FormRequest $request): array
    {
        try {
            $request->rules();
        } catch (InvalidOpenApiDefinitionException $exception) {
            return $exception->getMessages();
        }

        self::fail('Expected InvalidOpenApiDefinitionException was not thrown.');
    }

    public static function setUpBeforeClass(): void
    {
    }

    /**
     * @param Schema $property
     * @param array $expected
     */
    #[Test]
    #[DataProvider('singlePropertyConversionPattern')]
    public function canConvertOpenApiSchemaToLaravelRules(Schema $property, array $expected): void
    {
        setup:
        $class = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;
        };
        /** @var $instance RequestRuleGeneratorTrait */
        $instance = new FullAccessWrapper($class);

        when:
        $actual = $instance->convertRule($property);

        then:
        self::assertEquals($expected, $actual);
    }

    #[Test]
    public function booleanRulesAcceptTextAndPreserveNumericDependentValidation(): void
    {
        $request = new FullAccessWrapper(new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;
        });

        $rules = $request->convertRule(new Property('key', type: 'boolean'));
        $rules['reason'] = ['required_if:key,true'];

        self::assertSame(['reason'], Validator::make(['key' => 'true'], $rules)->errors()->keys());
        self::assertTrue(Validator::make(['key' => 'false'], $rules)->passes());
        self::assertSame(['key'], Validator::make(['key' => 'maybe'], $rules)->errors()->keys());
        self::assertSame(['reason'], Validator::make(['key' => '1'], $rules)->errors()->keys());
        self::assertTrue(Validator::make(['key' => '0'], $rules)->passes());
    }

    /**
     * @return array
     */
    public static function singlePropertyConversionPattern(): iterable
    {
        return [
            'nullable-true' => [new Property('key', nullable: true), ['key' => ['nullable']]],
            'nullable-false' => [new Property('key', nullable: false), ['key' => []]],
            'nullable-type-array|string' => [new Property('key', type: ['string', 'null']), ['key' => ['nullable', 'string']]],
            'nullable-type-array|integer' => [new Property('key', type: ['null', 'integer']), ['key' => ['nullable', 'integer']]],
            'nullable-type-array|array' => [new Property('key', type: ['array', 'null']), ['key' => ['nullable', 'array']]],
            'nullable-type-array|object' => [new Property('key', type: ['object', 'null']), ['key' => ['nullable', 'array']]],
            'type-array null with enum excluding null' => [new Property('key', type: ['string', 'null'], enum: ['a', 'b']), ['key' => ['string', Rule::in(['a', 'b'])]]],
            'type-array null with enum class excluding null' => [new Property('key', type: ['string', 'null'], enum: [Status::class]), ['key' => ['string', Rule::in(['available', 'pending', 'sold'])]]],
            'type-array without null' => [new Property('key', type: ['string']), ['key' => ['string']]],
            'string' => [new Property('key', type: 'string'), ['key' => ['string']]],
            'number' => [new Property('key', type: 'number'), ['key' => ['numeric']]],
            'integer' => [new Property('key', type: 'integer'), ['key' => ['integer']]],
            'validation-class' => [new Property('key', nullable: true, x: ['validation' => Integer::class]), ['key' => ['nullable', new Integer()]]],
            'validation-non-class' => [new Property('key', nullable: true, x: ['validation' => 'distinct']), ['key' => ['nullable', 'distinct']]],
            'validation-array|only non-class' => [new Property('key', nullable: true, x: ['validation' => ['distinct']]), ['key' => ['nullable', 'distinct']]],
            'validation-array|only class' => [new Property('key', nullable: true, x: ['validation' => [Integer::class]]), ['key' => ['nullable', new Integer()]]],
            'validation-array|non-class and class' => [new Property('key', nullable: true, x: ['validation' => ['distinct', Integer::class]]), ['key' => ['nullable', 'distinct', new Integer()]]],
            'array' => [new Property('key', type: 'array'), ['key' => ['array']]],
            'object' => [new Property('key', type: 'object'), ['key' => ['array']]],
            'enum' => [new Property('key', enum: [1, 2, 3]), ['key' => [Rule::in([1, 2,3])]]],
            'enum-class-string' => [new Property('key', enum: Status::class), ['key' => [new Enum(Status::class)]]],
            'enum-class-array' => [new Property('key', enum: [Status::class]), ['key' => [Rule::in(['available', 'pending', 'sold'])]]],
            'nullable-enum-class-array' => [new Property('key', type: ['string', 'null'], enum: [Status::class, null]), ['key' => ['nullable', 'string', Rule::in(['available', 'pending', 'sold'])]]],
            'legacy-nullable-enum-class-array' => [new Property('key', type: 'string', nullable: true, enum: [Status::class, null]), ['key' => ['nullable', 'string', Rule::in(['available', 'pending', 'sold'])]]],
            'enum-integer-class-array' => [new Property('key', enum: [EnumArrayNumberStatus::class, null]), ['key' => [Rule::in([0, 1])]]],
            'enum-unit-class-array' => [new Property('key', enum: [EnumArrayUnitStatus::class, null]), ['key' => [Rule::in(['AVAILABLE', 'PENDING'])]]],
            'enum-mixed-array' => [new Property('key', enum: [Status::class, EnumArrayNumberStatus::class, 'legacy', null]), ['key' => [Rule::in(['available', 'pending', 'sold', 0, 1, 'legacy'])]]],
            'enum-case-array' => [new Property('key', enum: [Status::AVAILABLE, null]), ['key' => [Rule::in([Status::AVAILABLE])]]],
            'enum-non-enum-class-array' => [new Property('key', enum: [FormRequest::class, 'UnknownEnumClass']), ['key' => [Rule::in([FormRequest::class, 'UnknownEnumClass'])]]],
            'maximum' => [new Property('key', maximum: 5), ['key' => ['max:5']]],
            'maxLength' => [new Property('key', maxLength: 5), ['key' => ['max:5']]],
            'minimum' => [new Property('key', minimum: 5), ['key' => ['min:5']]],
            'minLength' => [new Property('key', minLength: 5), ['key' => ['min:5']]],
            'minItems' => [new Property('key', minItems: 5), ['key' => ['min:5']]],
            'maxItems' => [new Property('key', maxItems: 5), ['key' => ['max:5']]],
            'pattern' => [new Property('key', pattern: '^[a-z]{3}_[0-9]+'), ['key' => ['regex:/^[a-z]{3}_[0-9]+/']]],
            'date_format:Ymd' => [new Property('key', pattern: '^[0-9]{4}(0[1-9]|1[0-2])[0-3][0-9]', maxLength: 8, minLength: 8, x: ['date_format' => 'Ymd']), ['key' => ['date_format:Ymd']]],
            'date_format:Ym' => [new Property('key', pattern: '^[0-9]{4}(0[1-9]|1[0-2])', maxLength: 6, minLength: 6, x: ['date_format' => 'Ym']), ['key' => ['date_format:Ym']]],
            'date_format:Hi' => [new Property('key', pattern: '^[0-2][0-9][0-5][0-9]', maxLength: 4, minLength: 4, x: ['date_format' => 'Hi']), ['key' => ['date_format:Hi']]],
        ];
    }

    #[Test]
    public function objectRequiredFieldsCanBeConverted(): void
    {
        setup:
        $class = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;
            #[Property(
                'test',
                required: [
                    'key1',
                    'key2',
                    'key3',
                    'key5',
                ],
                properties: [
                    new Property('key1', type: 'string'),
                    new Property('key2', type: 'string', nullable: true),
                    new Property('key3', type: 'string', nullable: false),
                    new Property('key4', type: 'string'),
                    new Property(
                        'key5',
                        type: 'array',
                        items: new Items(required: ['nestKey1'], properties: [new Property('nestKey1', type: 'integer')])
                    ),
                ],
                type: 'object'
            )]
            public array $test;
        };

        $expected = [
            'test.key1' => ['required_with:test', 'string'],
            'test.key2' => ['nullable', 'string'],
            'test.key3' => ['required_with:test', 'string'],
            'test.key4' => ['string'],
            'test.key5' => ['required_with:test', 'array'],
            'test.key5.*.nestKey1' => ['required_with:test.key5.*', 'integer'],
            'test' => ['array'],
        ];

        when:
        $actual = $class->rules();

        then:
        self::assertEquals($expected, $actual);
    }

    #[Test]
    public function requiredOnlyIfTheParentElementExists(): void
    {
        setup:
        $class = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(
                'parent',
                required: ['key1'],
                properties: [

                    new Property('key1', type: 'string'),
                    new Property('key2', type: 'string'),
                    new Property('key3', type: 'string'),
                ],
                type: 'object'
            )]
            public array $test;
        };

        $expected = [
            'parent.key1' => ['required_with:parent', 'string'],
            'parent.key2' => ['string'],
            'parent.key3' => ['string'],
            'parent' => ['array'],
        ];

        when:
        $actual = $class->rules();

        then:
        self::assertEquals($expected, $actual);
    }

    #[Test]
    public function nullableTypeArrayIsTreatedAsNullableInRules(): void
    {
        setup:
        $class = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(
                'parent',
                required: ['key1', 'key2'],
                properties: [
                    new Property('key1', type: ['string', 'null']),
                    new Property('key2', type: 'string'),
                ],
                type: ['object', 'null']
            )]
            public ?array $parent = null;

            #[Property('list', type: ['array', 'null'], items: new Items(type: 'string'))]
            public ?array $list = null;
        };

        $expected = [
            'parent.key1' => ['nullable', 'string'],
            'parent.key2' => ['required_with:parent', 'string'],
            'parent' => ['nullable', 'array'],
            'list' => ['nullable', 'array'],
            'list.*' => ['string'],
        ];

        when:
        $actual = $class->rules();

        then:
        self::assertEquals($expected, $actual);
    }

    #[Test]
    #[DataProvider('schemaDefinitionPropertyPattern')]
    #[DataProvider('schemaDefinitionParameterPattern')]
    public function errorOccursIfThereIsAConflictBetweenPropertyAndSchemaDefinition(FormRequest $instance, string $expectedMessage): void
    {
        expect:
        $this->expectException(InvalidOpenApiDefinitionException::class);
        $this->expectExceptionMessage($expectedMessage);
        $instance->rules();
    }

    /**
     * @return iterable
     */
    public static function schemaDefinitionPropertyPattern(): iterable
    {
        return [
            'property|schema:nullable, property:required' => [
                new class() extends FormRequest
                {
                    use RequestRuleGeneratorTrait;

                    #[Property('status', type: 'string', example: Status::AVAILABLE, nullable: true, enum: Status::class)]
                    public string $status;
                },
                '["status: Nullable definitions are different in property and schema. "]',
            ],
            'property|schema:nullable type array, property:required' => [
                new class() extends FormRequest
                {
                    use RequestRuleGeneratorTrait;

                    #[Property('status', type: ['string', 'null'], example: Status::AVAILABLE, enum: [Status::class, null])]
                    public string $status;
                },
                '["status: Nullable definitions are different in property and schema. "]',
            ],
            'property|schema:nullable type array with enum class (null not in enum), property:nullable' => [
                new class() extends FormRequest
                {
                    use RequestRuleGeneratorTrait;

                    #[Property('status', type: ['string', 'null'], example: Status::AVAILABLE, enum: Status::class)]
                    public ?string $status = null;
                },
                '["status: Nullable definitions are different in property and schema. "]',
            ],
            'property|schema:required, property:nullable type array' => [
                new class() extends FormRequest
                {
                    use RequestRuleGeneratorTrait;

                    #[Property('status', type: 'string', example: Status::AVAILABLE, enum: Status::class)]
                    public ?string $status = null;
                },
                '["status: Nullable definitions are different in property and schema. "]',
            ],
            'property|schema:integer nullable type array, property:string' => [
                new class() extends FormRequest
                {
                    use RequestRuleGeneratorTrait;

                    #[Property('status', type: ['integer', 'null'], example: Status::AVAILABLE, enum: [Status::class, null])]
                    public ?string $status = null;
                },
                '["status: Type definitions are different in property and schema. "]',
            ],
            'property|schema:required, property:nullable' => [
                new class() extends FormRequest
                {
                    use RequestRuleGeneratorTrait;

                    #[Property('status', type: 'string', example: Status::AVAILABLE, enum: Status::class)]
                    public ?string $status = null;
                },
                '["status: Nullable definitions are different in property and schema. "]',
            ],
            'property|schema:integer, property:string' => [
                new class() extends FormRequest
                {
                    use RequestRuleGeneratorTrait;

                    #[Property('status', type: 'integer', example: Status::AVAILABLE, nullable: true, enum: Status::class)]
                    public ?string $status = null;
                },
                '["status: Type definitions are different in property and schema. "]',
            ],
            'property|schema:nullable integer, property:required string' => [
                new class() extends FormRequest
                {
                    use RequestRuleGeneratorTrait;

                    #[Property('status', type: 'integer', example: Status::AVAILABLE, nullable: true, enum: Status::class)]
                    public string $status;
                },
                '["status: Nullable definitions are different in property and schema. ","status: Type definitions are different in property and schema. "]',
            ],
        ];
    }

    /**
     * @return iterable
     */
    public static function schemaDefinitionParameterPattern(): iterable
    {
        return [
            'Parameters|Schema:required, Property:nullable' => [
                new class() extends FormRequest
                {
                    use RequestRuleGeneratorTrait;

                    #[
                        Parameter('code', name: 'Code', in: 'path', required: true),
                        \OpenApi\Attributes\Schema(type: 'string', pattern: '^[0-9]{1,19}', example: '1000000004', maxLength: 19)
                    ]
                    public ?string $code = null;
                },
                '["code: Nullable definitions are different in property and schema. "]',
            ],
            'Parameters|Schema:nullable, Property:required' => [
                new class() extends FormRequest
                {
                    use RequestRuleGeneratorTrait;

                    #[
                        Parameter('code', name: 'Code', in: 'path', required: true),
                        \OpenApi\Attributes\Schema(type: 'string', pattern: '^[0-9]{1,19}', example: '1000000004', nullable: true, maxLength: 19)
                    ]
                    public string $code;
                },
                '["code: Nullable definitions are different in property and schema. "]',
            ],
            'Parameters|Schema:string, Property:integer' => [
                new class() extends FormRequest
                {
                    use RequestRuleGeneratorTrait;

                    #[
                        Parameter('code', name: 'Code', in: 'path', required: true),
                        \OpenApi\Attributes\Schema(type: 'string', pattern: '^[0-9]{1,19}', example: '1000000004', maxLength: 19)
                    ]
                    public int $code;
                },
                '["code: Type definitions are different in property and schema. "]',
            ],
            'Parameters|schema:required string, property:nullable integer' => [
                new class() extends FormRequest
                {
                    use RequestRuleGeneratorTrait;

                    #[
                        Parameter('code', name: 'Code', in: 'path', required: true),
                        \OpenApi\Attributes\Schema(type: 'string', pattern: '^[0-9]{1,19}', example: '1000000004', maxLength: 19)
                    ]
                    public ?int $code = null;
                },
                '["code: Nullable definitions are different in property and schema. ","code: Type definitions are different in property and schema. "]',
            ],
        ];
    }

    #[Test]
    public function arrayRequiredFieldsCanBeConverted(): void
    {
        setup:
        $class = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;
            #[Property(
                title: 'test',
                type: 'array',
                items: new Items(
                    required: [
                        'key1',
                        'key2',
                        'key3',
                    ],
                    properties: [
                        new Property('key1', type: 'string'),
                        new Property('key2', type: 'string', nullable: false),
                        new Property('key3', type: 'string', nullable: true),
                        new Property('key4', type: 'string'),
                    ]
                )
            )]
            public array $test;
        };

        $expected = [
            'test' => ['array'],
            'test.*.key1' => ['required_with:test.*', 'string'],
            'test.*.key2' => ['required_with:test.*', 'string'],
            'test.*.key3' => ['nullable', 'string'],
            'test.*.key4' => ['string'],
        ];

        when:
        $actual = $class->rules();

        then:
        self::assertEqualsCanonicalizing($expected, $actual);
    }

    #[Test]
    public function multiTieredPropertiesCanBeConverted(): void
    {
        setup:
        $class = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;
            #[Property(
                title: 'test',
                type: 'array',
                items: new Items(
                    required: [
                        'key1',
                        'key2',
                    ],
                    properties: [
                        new Property('key1', type: 'string'),
                        new Property('key2', type: 'string'),
                        new Property(
                            'key3',
                            type: 'array',
                            items: new Items(
                                properties:  [
                                    new Property('key3-1', type: 'string'),
                                ],
                            )
                        ),
                        new Property(
                            'key4',
                            properties: [
                                new Property('key4-1', type: 'string'),
                                new Property(
                                    'key4-2',
                                    properties: [
                                        new Property('key4-2-1', type: 'string'),
                                    ],
                                    type: 'object'
                                ),
                            ],
                            type: 'object',
                        ),
                    ]
                )
            )]
            public array $test;
        };

        $expected = [
            'test' => ['array'],
            'test.*.key1' => ['required_with:test.*', 'string'],
            'test.*.key2' => ['required_with:test.*', 'string'],
            'test.*.key3' => ['array'],
            'test.*.key3.*.key3-1' => ['string'],
            'test.*.key4.key4-1' => ['string'],
            'test.*.key4.key4-2.key4-2-1' => ['string'],
            'test.*.key4' => ['array'],
            'test.*.key4.key4-2' => ['array'],
        ];

        when:
        $actual = $class->rules();

        then:
        self::assertEquals($expected, $actual);
    }

    #[Test]
    public function combinationOfParameterAndSchemaCanBeConverted(): void
    {
        setup:
        $class = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;
            #[
                Parameter('Key', name: 'key', required: true),
                \OpenApi\Attributes\Schema(type: 'string', pattern: '^[0-9]{1,19}', maxLength: 19)
            ]
            public string $test;
        };

        $expected = [
            'key' => [
                'required',
                'string',
                'max:19',
                'regex:/^[0-9]{1,19}/',
            ],
        ];

        when:
        $actual = $class->rules();

        then:
        self::assertSame($expected, $actual);
    }

    #[Test]
    public function propertyNameRatherThanTitleIdentifiesRequiredInput(): void
    {
        setup:
        $request = new FieldNameRequiredRequest();

        when:
        $rules = $request->rules();

        then:
        self::assertSame(['code' => ['required', 'string']], $rules);
        self::assertFalse(Validator::make([], $rules)->passes());
        self::assertTrue(Validator::make(['code' => 'abc'], $rules)->passes());
    }

    #[Test]
    public function propertyWithoutNameUsesPhpNameRatherThanTitle(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(title: 'label', type: 'string')]
            public string $realName;
        };

        when:
        $rules = $request->rules();

        then:
        self::assertSame(['realName' => ['string']], $rules);
    }

    #[Test]
    public function schemaWithoutParameterUsesPhpName(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[\OpenApi\Attributes\Schema(type: 'string', maxLength: 3)]
            public string $code;
        };

        when:
        $rules = $request->rules();

        then:
        self::assertSame(['code' => ['string', 'max:3']], $rules);
        self::assertFalse(Validator::make(['code' => 'long'], $rules)->passes());
        self::assertTrue(Validator::make(['code' => 'abc'], $rules)->passes());
    }

    #[Test]
    public function arrayParameterUsesNameWithoutTrailingBrackets(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Parameter(name: 'ids[]', in: 'query'), \OpenApi\Attributes\Schema(type: 'array', items: new Items(type: 'integer'))]
            public array $values;
        };

        when:
        $rules = $request->rules();

        then:
        self::assertEquals(['ids' => ['array'], 'ids.*' => ['integer']], $rules);
    }

    #[Test]
    public function emptyOrBracketOnlyParameterNameFallsBackToPhpPropertyName(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Parameter(name: '', in: 'query'), \OpenApi\Attributes\Schema(type: 'string', maxLength: 3)]
            public string $code;

            #[Parameter(name: '[]', in: 'query'), \OpenApi\Attributes\Schema(type: 'array', items: new Items(type: 'string'))]
            public array $items;
        };

        when:
        $rules = $request->rules();

        then:
        self::assertSame([
            'code' => ['string', 'max:3'],
            'items' => ['array'],
            'items.*' => ['string'],
        ], $rules);
        self::assertFalse(Validator::make(['code' => 'long', 'items' => ['ok']], $rules)->passes());
        self::assertFalse(Validator::make(['code' => 'abc', 'items' => [123]], $rules)->passes());
    }

    #[Test]
    public function nestedPropertiesUseInputNamesInsteadOfTitles(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(property: 'parent', ref: '#/components/schemas/FieldNameNestedObject')]
            public FieldNameNestedObject $otherName;
        };

        when:
        $rules = $request->rules();

        then:
        self::assertEquals([
            'parent' => ['array'],
            'parent.code' => ['required_unless:parent,null', 'string'],
            'parent.realName' => ['string'],
            'parent.schemaCode' => ['required_unless:parent,null', 'string', 'max:3'],
            'parent.tags' => ['present_unless:parent,null', 'array'],
            'parent.tags.*' => ['integer'],
        ], $rules);
    }

    #[Test]
    public function fieldNameResolutionHonorsNamesAndFallbacks(): void
    {
        setup:
        $request = new class
        {
            #[ExtendedProperty(property: 'explicit'), Parameter(name: 'other')]
            public string $subclass;

            #[Property(property: '', type: 'string'), Parameter(name: 'part[]name[]')]
            public string $emptyProperty;

            #[Parameter]
            public string $unnamedParameter;
        };

        when:
        $class = new ReflectionClass($request);

        then:
        self::assertSame('explicit', FieldNameResolver::resolve($class->getProperty('subclass')));
        self::assertSame('part[]name', FieldNameResolver::resolve($class->getProperty('emptyProperty')));
        self::assertSame('unnamedParameter', FieldNameResolver::resolve($class->getProperty('unnamedParameter')));
    }

    #[Test]
    public function allowsRulesToBeSpecifiedForAllElementsOfAChildElementOfAnArrayOmittingThePropertyName(): void
    {
        setup:
        $class = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;
            #[
                Property(
                    'parent',
                    type: 'array',
                    items: new Items(
                        properties: [
                            new Property(
                                'key',
                                type: 'array',
                                items: new Items(
                                    type: 'integer',
                                    format: 'int32',
                                    maximum:12,
                                    minimum:9,
                                ),
                                nullable: false,
                                maxItems: 5,
                                minItems: 1,
                            ),
                        ],
                        type: 'array',
                    ),
                ),
            ]
            public array $test;
        };

        $expected = [
            'parent' => ['array'],
            'parent.*.key' => [
                'array',
                'max:5',
                'min:1',
            ],
            'parent.*.key.*' => [
                'integer',
                'max:12',
                'min:9',
            ],
        ];

        when:
        $actual = $class->rules();

        then:
        self::assertEquals($expected, $actual);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function propertyAndSchemaCombinationsCanBeConverted(): void
    {
        setup:
        $class = new ForClassSchemaAndPropertyTest();
        $expected = [
            'key1' => ['required', 'string'],
            'key2' => ['integer'],
            'key3' => ['required', 'string'],
            'key4' => ['present', 'array', 'max:2', 'min:1'],
            'key4.*.nestKey1' => ['required_with:key4.*', 'integer'],
            'key5' => ['present', 'array'],
            'key5.key5-1' => ['string'],
            'key6' => ['nullable', 'array','max:5','min:0'],
            'key6.*' => ['string', new Enum(Status::class)],
            'key7' => ['present', 'array'],
            'key7.*' => ['integer', 'max:10', 'min:0'],
        ];

        when:
        $actual = $class->rules();

        then:
        // Enum object is different, so it is not SAME
        self::assertEquals($expected, $actual);
    }

    /**
     * @test
     */
    #[Test]
    public function nestedSchemasCanBeConverted(): void
    {
        setup:
        $class = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[
                Property('parent', type: 'string', format: 'string', nullable: true, maxLength: 10),
            ]
            public ?string $test = null;

            #[
                Property(
                    property: 'nested',
                    ref: '#/components/schemas/NestedObject',
                ),
            ]
            public NestedObject $nested;
        };

        $expected = [
            'parent' => ['nullable', 'string', 'max:10'],
            'nested' => ['array'],
            'nested.id' => [
                'required_unless:nested,null',
                'integer',
                'min:1',
            ],
            'nested.name' => [
                'string',
            ],
        ];

        when:
        $actual = $class->rules();

        then:
        self::assertEquals($expected, $actual);
    }

    #[Test]
    public function propertyAttributeSubclassInNestedSchemaCanBeConverted(): void
    {
        setup:
        $class = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[
                Property(
                    property: 'nested',
                    ref: '#/components/schemas/NestedObjectWithPropertySubclass',
                ),
            ]
            public NestedObjectWithPropertySubclass $nested;
        };

        $expected = [
            'nested' => ['array'],
            'nested.extended' => [
                'required_unless:nested,null',
                'string',
                'max:5',
                'min:3',
                'regex:/^[0-9]{3,5}$/',
            ],
        ];

        when:
        $actual = $class->rules();

        then:
        self::assertEquals($expected, $actual);
    }

    #[Test]
    public function nullableEnumParameterCanBeConverted(): void
    {
        setup:
        $class = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;
            #[
                Parameter('Status', name: 'status', required: false),
                \OpenApi\Attributes\Schema(type: 'string', nullable: true, enum: Status::class)
            ]
            public ?string $status = null;
        };

        $expected = [
            'status' => [
                'nullable',
                'string',
                new Enum(Status::class),
            ],
        ];

        when:
        $actual = $class->rules();

        then:
        self::assertEquals($expected, $actual);
    }

    #[Test]
    #[DataProvider('nullableEnumArrayValues')]
    public function nullableEnumArraysValidateExpandedValues(mixed $value, bool $expected): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property('status', type: ['string', 'null'], enum: [Status::class, 'legacy', null])]
            public ?string $status = null;
        };

        when:
        $validator = Validator::make(['status' => $value], $request->rules());

        then:
        self::assertSame($expected, $validator->passes());
    }

    public static function nullableEnumArrayValues(): iterable
    {
        return [
            'first enum value' => ['available', true],
            'second enum value' => ['pending', true],
            'third enum value' => ['sold', true],
            'literal value' => ['legacy', true],
            'null' => [null, true],
            'invalid value' => ['invalid', false],
            'enum class is not a value' => [Status::class, false],
            'wrong type' => [1, false],
        ];
    }

    #[Test]
    public function nullOnlyOrOmittedTypeDoesNotThrowInConsistencyCheck(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property('nullOnly', type: ['null'])]
            public ?string $nullOnly = null;

            #[Property('omitted', nullable: true)]
            public ?string $omitted = null;
        };

        when:
        $rules = $request->rules();

        then:
        self::assertSame(['nullOnly' => ['nullable'], 'omitted' => ['nullable']], $rules);
    }

    #[Test]
    public function nullableEnumArraysValidateNestedIntegerItems(): void
    {
        setup:
        $request = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(
                'statuses',
                type: 'array',
                items: new Items(type: ['integer', 'null'], enum: [EnumArrayNumberStatus::class, null])
            )]
            public array $statuses;
        };

        when:
        $rules = $request->rules();

        then:
        self::assertTrue(Validator::make(['statuses' => [0, 1, null]], $rules)->passes());
        self::assertSame(
            ['statuses.1'],
            Validator::make(['statuses' => [0, 2, null]], $rules)->errors()->keys()
        );
    }
}

#[\OpenApi\Attributes\Schema(required: ['code'])]
class FieldNameRequiredRequest extends FormRequest
{
    use RequestRuleGeneratorTrait;

    #[Property(property: 'code', title: 'Facility code', type: 'string')]
    public string $code;
}

#[\OpenApi\Attributes\Schema(required: ['code', 'schemaCode'])]
class FieldNameNestedObject
{
    #[Property(property: 'code', title: 'Label', type: 'string')]
    public string $code;

    #[Property(title: 'label', type: 'string')]
    public string $realName;

    #[\OpenApi\Attributes\Schema(title: 'Schema label', type: 'string', maxLength: 3)]
    public string $schemaCode;

    #[Parameter(name: 'tags[]', in: 'query', required: true), \OpenApi\Attributes\Schema(type: 'array', items: new Items(type: 'integer'))]
    public array $tagValues;

    #[Property(property: 'hidden', type: 'string')]
    protected string $hidden = '';
}

#[\OpenApi\Attributes\Schema]
class DuplicateNestedFieldObject
{
    #[Property(type: 'string')]
    #[\OpenApi\Attributes\Schema(type: 'string', maxLength: 3)]
    public string $code;
}

// This is a test class for "Property/Schema combination can be converted". Because it cannot be defined in the class attribute anonymous class
#[
    \OpenApi\Attributes\Schema(
        required: ['key1', 'key3', 'key4', 'key5', 'key7']
    )
]
class ForClassSchemaAndPropertyTest extends FormRequest
{
    use RequestRuleGeneratorTrait;
    #[Property(title: 'key1', type: 'string')]
    public string $key1;

    #[Property(title: 'key2', type: 'integer')]
    public int $key2;

    #[Property(title: 'key3', type: 'string')]
    public string $key3;

    #[Property(
        title: 'key4',
        type: 'array',
        items: new Items(required: ['nestKey1'], properties: [new Property('nestKey1', type: 'integer')]),
        maxItems: 2,
        minItems: 1
    )]
    public array $key4;

    #[Property(
        'key5',
        properties: [
            new Property('key5-1', type: 'string'),
        ],
        type: 'object'
    )]
    public array $key5;

    #[Property('key6', type: 'array', items: new Items(
        type: 'string',
        enum: Status::class,
    ), nullable: true, maxItems: 5, minItems: 0)]
    public ?array $key6 = null;

    #[Property(
        'key7',
        type: 'array',
        items: new Items(
            type: 'integer',
            maximum: 10,
            minimum: 0,
        ),
        nullable: false,
    )]
    public array $key7;
}

enum Status: string
{
    case AVAILABLE = 'available';
    case PENDING = 'pending';
    case SOLD = 'sold';
}

enum EnumArrayNumberStatus: int
{
    case AVAILABLE = 0;
    case PENDING = 1;
}

enum EnumArrayUnitStatus
{
    case AVAILABLE;
    case PENDING;
}

#[\OpenApi\Attributes\Schema(
    schema: 'NestedObject',
    required: ['id']
)]
class NestedObject extends FormRequest
{
    use RequestRuleGeneratorTrait;

    #[Property(
        property: 'id',
        title: 'id',
        description: 'id',
        type: 'integer',
        format: 'int',
        minimum: 1
    )]
    public int $id;

    #[Property(
        property: 'name',
        title: 'name',
        description: 'name',
        type: 'string',
        format: 'string'
    )]
    public string $name;
}

#[\OpenApi\Attributes\Schema(
    schema: 'NestedObjectWithPropertySubclass',
    required: ['extended']
)]
class NestedObjectWithPropertySubclass extends FormRequest
{
    use RequestRuleGeneratorTrait;

    #[ExtendedProperty(property: 'extended')]
    public string $extended;
}
