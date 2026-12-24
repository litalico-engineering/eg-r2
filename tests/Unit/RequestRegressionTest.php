<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Email;
use Illuminate\Validation\Rules\Password;
use Litalico\EgR2\Exceptions\InvalidOpenApiDefinitionException;
use Litalico\EgR2\Http\Requests\FormRequestPropertyHandlerTrait;
use Litalico\EgR2\Http\Requests\RequestRuleGeneratorTrait;
use Litalico\EgR2\Rules\Integer;
use OpenApi\Attributes\AdditionalProperties;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Requests\RejectBad;
use Tests\Fixtures\Requests\RequiredBaseRequest;
use Tests\TestCase;

final class RequestRegressionTest extends TestCase
{
    #[Test]
    public function objectPropertiesReceiveValidatedObjects(): void
    {
        $form = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;
            use FormRequestPropertyHandlerTrait;

            #[Property(type: 'object')]
            public object $details;
        };
        $form->setContainer($this->app);
        $form->merge(['details' => ['name' => 'Alice']]);
        $form->validateResolved();
        self::assertSame('Alice', $form->details->name);
        self::assertFalse(Validator::make(['details' => 'bad'], $form->rules())->passes());
    }

    #[Test]
    public function freeFormObjectsAndMapsValidateOnlyTheirContainer(): void
    {
        $form = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(type: 'object')]
            public array $free;

            #[Property(type: 'object', additionalProperties: new AdditionalProperties(type: 'integer'))]
            public array $map;
        };
        self::assertSame(['free' => ['array'], 'map' => ['array']], $form->rules());
        self::assertFalse(Validator::make(['map' => 'bad'], $form->rules())->passes());
    }

    #[Test]
    public function numbersAcceptFloatAndIntProperties(): void
    {
        $form = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(type: 'number')]
            public float $price;

            #[Property(type: 'number')]
            public int $count;
        };
        self::assertTrue(Validator::make(['price' => 2.5, 'count' => 1], $form->rules())->passes());
        self::assertFalse(Validator::make(['price' => 'bad'], $form->rules())->passes());
    }

    #[Test]
    public function schemaRulesStillApplyWithoutNamedTypes(): void
    {
        $form = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;
            use FormRequestPropertyHandlerTrait;

            #[Property(type: 'string')]
            public $value;

            #[Property(type: 'string')]
            public int|string $code;
        };
        $form->setContainer($this->app);
        $form->merge(['value' => 'a', 'code' => 'b']);
        $form->validateResolved();
        self::assertSame('b', $form->code);
        self::assertFalse(Validator::make(['value' => 1], $form->rules())->passes());
    }

    #[Test]
    public function fileRulesPreserveRequiredAndOtherConstraints(): void
    {
        $form = new #[Schema(required: ['file'])] class extends FormRequest
        {
            use RequestRuleGeneratorTrait;
            use FormRequestPropertyHandlerTrait;

            #[Property(x: ['mimes' => 'pdf'])]
            public UploadedFile $file;

            #[Property(type: 'string', nullable: true, x: ['validation' => 'max:20', 'mimes' => 'pdf'])]
            public ?UploadedFile $attachment;
        };
        self::assertSame(['nullable', 'max:20', 'file', 'mimes:pdf'], $form->rules()['attachment']);
        self::assertFalse(Validator::make([], $form->rules())->passes());
        self::assertFalse(Validator::make(['file' => UploadedFile::fake()->create('bad.txt')], $form->rules())->passes());
        $file = UploadedFile::fake()->create('ok.pdf');
        $form->files->set('file', $file);
        $form->setContainer($this->app);
        $form->validateResolved();
        self::assertSame($file, $form->file);
    }
    #[Test]
    public function slashEscapingPreservesPatternsAndLaravelOverrides(): void
    {
        $form = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(type: 'string', pattern: '^\d+/\d+$')]
            public string $fraction;

            #[Property(type: 'string', pattern: '^a\/b/c$')]
            public string $mixed;

            #[Property(type: 'string', pattern: '^a/b$', x: ['pattern' => '~^x/y$~i'])]
            public string $custom;
        };
        $rules = $form->rules();
        self::assertTrue(Validator::make(['fraction' => '1/2', 'mixed' => 'a/b/c', 'custom' => 'X/y'], $rules)->passes());
        self::assertFalse(Validator::make(['fraction' => '1-2'], $rules)->passes());
        self::assertFalse(Validator::make(['custom' => 'a/b'], $rules)->passes());
    }
    #[Test]
    public function requiredFieldsCombineAncestorsTraitsAndChild(): void
    {
        $form = new #[Schema(required: ['child'])] class extends RequiredBaseRequest
        {
            #[Property(type: 'string')]
            public string $child;
        };
        $errors = Validator::make([], $form->rules())->errors();
        self::assertEqualsCanonicalizing(['base', 'shared', 'child'], $errors->keys());
    }
    #[Test]
    public function customRulesRunAlongsideLaravelStrings(): void
    {
        $form = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(type: 'string', x: ['validation' => Email::class])]
            public string $mail;

            #[Property(x: ['validation' => [RejectBad::class, 'min:2']])]
            public string $value;

            #[Property(x: ['validation' => Integer::class])]
            public int $count;
        };
        $rules = $form->rules();
        self::assertTrue(Validator::make(['mail' => 'a@example.com', 'value' => 'good', 'count' => 1], $rules)->passes());
        $bad = Validator::make(['mail' => 'x', 'value' => 'bad', 'count' => '1'], $rules);
        self::assertSame(['mail', 'value', 'count'], $bad->errors()->keys());
        self::assertFalse(Validator::make(['value' => 'x'], $rules)->passes());
    }

    #[Test]
    public function invalidRuleDefinitionsIdentifyTheClass(): void
    {
        $form = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait {
                convertRule as public;
            }
        };
        foreach ([FormRequest::class, Password::class, 'Missing\\Rule'] as $class) {
            try {
                $form->convertRule(new Property('x', x: ['validation' => $class]));
                self::fail("Accepted {$class}");
            } catch (InvalidOpenApiDefinitionException $exception) {
                self::assertStringContainsString($class, $exception->getMessages()[0]);
            }
        }
    }
}
