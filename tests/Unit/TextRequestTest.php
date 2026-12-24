<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Validator;
use Litalico\EgR2\Http\Requests\FormRequestPropertyHandlerTrait;
use Litalico\EgR2\Http\Requests\RequestRuleGeneratorTrait;
use OpenApi\Attributes\Items;
use OpenApi\Attributes\Property;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Requests\ScalarRequest;
use Tests\TestCase;
use function in_array;

final class TextRequestTest extends TestCase
{
    #[Test]
    public function textInputsValidateAndHydrateIntegersAndBooleans(): void
    {
        foreach (['', 'application/x-www-form-urlencoded', 'multipart/form-data'] as $type) {
            $method = $type === '' ? 'GET' : 'POST';
            foreach (['true' => true, 'false' => false, '1' => true, '0' => false] as $flag => $expected) {
                $input = ['page' => '5', 'flag' => (string) $flag];
                $form = ScalarRequest::create('/', $method, $input, [], [], ['CONTENT_TYPE' => $type]);
                $form->setContainer($this->app);
                $form->validateResolved();
                self::assertSame(5, $form->page);
                self::assertSame($expected, $form->flag);
            }
            $invalid = Validator::make(['page' => '1.2', 'flag' => 'maybe'], $form->rules());
            self::assertSame(['page', 'flag'], $invalid->errors()->keys());
        }
    }

    #[Test]
    public function jsonRequiresIntegerTokensButQueryValuesRemainText(): void
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        $form = ScalarRequest::create('/', 'POST', [], [], [], $server, '{"page":"5","flag":false}');
        self::assertSame(['page'], Validator::make($form->all(), $form->rules())->errors()->keys());
        $form = ScalarRequest::create('/?flag=false', 'POST', [], [], [], $server, '{"page":5}');
        $form->setContainer($this->app);
        $form->validateResolved();
        self::assertSame(5, $form->page);
        self::assertFalse($form->flag);
    }

    #[Test]
    public function numericBooleanTextStillTriggersDependentRules(): void
    {
        $rules = (new ScalarRequest())->rules();
        $rules['reason'] = ['required_if:flag,true'];
        foreach (['1', 'true', '0', 'false'] as $flag) {
            $errors = Validator::make(['page' => '1', 'flag' => $flag], $rules)->errors();
            self::assertSame(in_array($flag, ['1', 'true'], true) ? ['reason'] : [], $errors->keys());
        }
    }

    #[Test]
    public function queryArrayItemsKeepTheirSourceOnJsonRequests(): void
    {
        $form = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;

            #[Property(type: 'array', items: new Items(type: 'integer'))]
            public array $ids;
        };
        $form->headers->set('Content-Type', 'application/json');
        $form->query->set('ids', ['5']);
        self::assertTrue(Validator::make($form->all(), $form->rules())->passes());
        $form->json()->set('ids', ['5']);
        self::assertSame(['ids.0'], Validator::make($form->all(), $form->rules())->errors()->keys());
    }

    #[Test]
    public function routeTextCanSupplyValidationDataOnJsonRequests(): void
    {
        $form = new class extends FormRequest
        {
            use RequestRuleGeneratorTrait;
            use FormRequestPropertyHandlerTrait;

            #[Property(type: 'integer')]
            public int $page;

            public function validationData(): array
            {
                return $this->all() + ['page' => $this->route('page')];
            }
        };
        $form->headers->set('Content-Type', 'application/json');
        $route = new Route('POST', '/{page}', static fn () => null);
        $route->bind(Request::create('/5', 'POST'));
        $form->setRouteResolver(static fn () => $route);
        self::assertSame([], Validator::make($form->validationData(), $form->rules())->errors()->keys());
        $form->setContainer($this->app);
        $form->validateResolved();
        self::assertSame(5, $form->page);
        $form->json()->set('page', '5');
        self::assertSame(['page'], Validator::make($form->validationData(), $form->rules())->errors()->keys());
    }
}
