<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Support\Facades\Validator;
use Litalico\EgR2\Exceptions\InvalidOpenApiDefinitionException;
use OpenApi\Attributes\Property;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Requests\CircularDto;
use Tests\Fixtures\Requests\FlexibleDto;
use Tests\Fixtures\Requests\OuterRequest;
use Tests\Fixtures\Requests\RequestState;
use Tests\TestCase;

final class NestedRequestTest extends TestCase
{
    #[Test]
    public function propertiesWithoutRulesUseDefaultsEvenWhenSubmitted(): void
    {
        $form = new class extends OuterRequest
        {
            public int $count;
            public ?string $note;
            public bool $admin = false;

            #[Property(type: 'string', nullable: true, default: 'default')]
            public ?string $label;
        };
        $form->setContainer($this->app);
        $form->merge(['count' => 9, 'note' => 'extra', 'admin' => true, 'label' => 'extra']);
        $form->setValidator(Validator::make($form->validationData(), []));
        $form->validateResolved();
        self::assertSame(0, $form->count);
        self::assertNull($form->note);
        self::assertFalse($form->admin);
        self::assertSame('default', $form->label);
    }

    #[Test]
    public function schemaEnumsValidateAndHydrateAsScalars(): void
    {
        $form = new class extends OuterRequest
        {
            #[Property(type: 'string', enum: RequestState::class)]
            public RequestState $state;
        };
        $form->setContainer($this->app);
        $form->merge(['details' => ['inner' => null], 'state' => 'ready']);
        self::assertSame([], Validator::make($form->validationData(), $form->rules())->errors()->keys());
        self::assertTrue(Validator::make(['state' => 'unknown'], $form->rules())->errors()->has('state'));
        $form->validateResolved();
        self::assertSame(RequestState::Ready, $form->state);
    }

    #[Test]
    public function nestedPropertiesMayHaveWiderPhpTypes(): void
    {
        $form = new class extends OuterRequest
        {
            public FlexibleDto $data;
        };
        $form->setContainer($this->app);
        $form->merge(['details' => ['inner' => null], 'data' => ['name' => 'Ada', 'id' => 5]]);
        $form->validateResolved();
        self::assertSame('Ada', $form->data->name);
        self::assertSame(5, $form->data->id);
        self::assertTrue(Validator::make(['data' => ['name' => null]], $form->rules())->errors()->has('data.name'));
    }

    #[Test]
    public function nestedHydrationFollowsTheInstalledValidator(): void
    {
        $form = new OuterRequest();
        $form->setContainer($this->app);
        $form->merge(['details' => ['inner' => ['item_code' => 'extra', 'admin' => true]]]);
        $form->setValidator(Validator::make($form->validationData(), ['details' => 'array', 'details.inner' => 'array']));
        $form->validateResolved();
        self::assertSame('', $form->middle->child->code);
        self::assertFalse($form->middle->child->admin);
    }

    #[Test]
    public function nestedArraysKeepOnlyValidatedChildren(): void
    {
        $form = new OuterRequest();
        $form->setContainer($this->app);
        $form->merge(['details' => ['inner' => [
            'item_code' => 'abc',
            'address' => ['city' => 'Tokyo', 'extra' => true],
        ]]]);
        $form->validateResolved();
        self::assertSame(['city' => 'Tokyo'], $form->middle->child->address);
    }

    #[Test]
    public function nestedPresenceDependsOnTheImmediateParent(): void
    {
        $form = new OuterRequest();
        $rules = $form->rules();
        foreach ([
            [[], 'details'],
            [['details' => null], 'details'],
            [['details' => 'bad'], 'details'],
            [['details' => []], 'details.inner'],
            [['details' => ['inner' => []]], 'details.inner.item_code'],
            [['details' => ['inner' => ['item_code' => 'long']]], 'details.inner.item_code'],
            [['details' => ['inner' => null], 'optional' => []], 'optional.inner'],
        ] as list($data, $key)) {
            self::assertTrue(Validator::make($data, $rules)->errors()->has($key), $key);
        }
        $form->merge(['details' => ['inner' => null], 'optional' => null]);
        $form->setContainer($this->app);
        $form->validateResolved();
        self::assertNull($form->middle->child);
        self::assertNull($form->optional);
    }

    #[Test]
    public function nestedLabelsAndHydrationUseOnlyDeclaredFields(): void
    {
        $form = new OuterRequest();
        $form->setContainer($this->app);
        $form->merge(['details' => ['admin' => true, 'inner' => ['item_code' => 'abc', 'admin' => true]]]);
        $form->validateResolved();
        self::assertSame('abc', $form->middle->child->code);
        self::assertFalse($form->middle->admin);
        self::assertFalse($form->middle->child->admin);
        self::assertNull($form->optional);
        self::assertSame('Details', $form->attributes()['details']);
        self::assertSame('Item code', $form->attributes()['details.inner.item_code']);
    }

    #[Test]
    public function nestedNamesCannotOverwriteOtherRules(): void
    {
        $form = new class extends OuterRequest
        {
            #[Property(property: 'details.inner.item_code', type: 'string')]
            public string $other;
        };
        $this->expectException(InvalidOpenApiDefinitionException::class);
        $this->expectExceptionMessage('details.inner.item_code');
        $form->rules();
    }

    #[Test]
    public function circularSchemaDefinitionsFailDuringRulesAndLabels(): void
    {
        $form = new class extends OuterRequest
        {
            public CircularDto $loop;
        };
        foreach (['rules', 'attributes'] as $method) {
            try {
                $form->{$method}();
                self::fail('Expected a cycle error');
            } catch (InvalidOpenApiDefinitionException $exception) {
                self::assertStringContainsString('next', $exception->getMessage());
            }
        }
    }
}
