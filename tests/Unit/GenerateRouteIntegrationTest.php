<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Http\Request;
use Litalico\EgR2\Services\NameSpaceFindService;
use Mockery;
use OpenApi\Attributes\Query;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Routes\AbstractController;
use Tests\Fixtures\Routes\ChildController;
use Tests\Fixtures\Routes\DuplicateController;
use Tests\Fixtures\Routes\ItemController;
use Tests\Fixtures\Routes\ParentController;
use Tests\Fixtures\Routes\ProfileController;
use Tests\Fixtures\Routes\QueryController;
use Tests\Fixtures\Routes\VerbController;
use Tests\Fixtures\Security\ResourceController;
use Tests\TestCase;

class GenerateRouteIntegrationTest extends TestCase
{
    #[Test]
    public function inherited_operations_use_the_discovered_concrete_parent_once(): void
    {
        $this->loadRoutes([ChildController::class, ParentController::class, AbstractController::class]);
        $this->get('/parent')->assertContent(ParentController::class);
        $this->get('/inherited')->assertContent(ParentController::class);
    }

    #[Test]
    public function inherited_operations_remain_available_on_the_only_concrete_controller(): void
    {
        $this->loadRoutes([AbstractController::class, ChildController::class]);
        $this->get('/parent')->assertContent(ChildController::class);
        $this->get('/inherited')->assertContent(ChildController::class);
    }

    #[Test]
    public function concrete_paths_win_within_and_across_controllers(): void
    {
        $this->loadRoutes([ResourceController::class, ProfileController::class]);
        $this->get('/resources/me')->assertContent('me');
        $this->get('/users/current')->assertContent('current user');
        $this->get('/users/42')->assertContent('42');
        self::assertSame('show', app('router')->getRoutes()->match(Request::create('/resources/42'))->getActionMethod());
    }

    #[Test]
    public function duplicate_explicit_names_are_rejected(): void
    {
        $this->expectExceptionMessage('api.showResource');
        $this->loadRoutes([ResourceController::class, DuplicateController::class]);
    }

    #[Test]
    public function duplicate_fallback_names_identify_both_actions(): void
    {
        $this->expectExceptionMessageMatches('/api\.show.*ItemController::show.*DuplicateController::show.*operationId/');
        $this->loadRoutes([ItemController::class, DuplicateController::class]);
    }

    #[Test]
    public function only_trailing_optional_arguments_can_be_omitted(): void
    {
        $this->loadRoutes([ItemController::class]);
        $this->get('/items/s1/i1/red')->assertContent('s1:i1:red');
        $this->get('/items/s1/i1')->assertContent('s1:i1:');
        $this->get('/items/s1')->assertContent('s1::');
        $this->get('/items')->assertNotFound();
        $this->get('/shops/s1/i1')->assertContent('GET:s1:i1');
        $this->get('/shops/s1')->assertContent('GET:s1:');
        $this->get('/shops')->assertNotFound();
        self::assertSame('archive/{year}/summary', app('router')->getRoutes()->match(Request::create('/archive/2026/summary'))->uri());
    }

    #[Test]
    public function explicit_head_wins_in_either_order_and_trace_loads(): void
    {
        $this->loadRoutes([VerbController::class]);
        $routes = app('router')->getRoutes();
        foreach ([$routes, $routes->toCompiledRouteCollection(app('router'), $this->app)] as $collection) {
            foreach (['GET' => 'get', 'HEAD' => 'head'] as $verb => $action) {
                self::assertSame($action.'A', $collection->match(Request::create('/a', $verb))->getActionMethod());
                self::assertSame($action.'B', $collection->match(Request::create('/b', $verb))->getActionMethod());
            }
            self::assertSame('implicit', $collection->match(Request::create('/implicit', 'HEAD'))->getActionMethod());
        }
        self::assertSame('trace', $routes->match(Request::create('/a', 'TRACE'))->getActionMethod());
    }

    #[Test]
    public function query_loads_when_supported_by_swagger_php(): void
    {
        if (!class_exists(Query::class)) {
            self::markTestSkipped('QUERY requires swagger-php 6.');
        }
        $this->loadRoutes([QueryController::class]);
        self::assertSame('query', app('router')->getRoutes()->match(Request::create('/q', 'QUERY'))->getActionMethod());
    }

    /** @param list<class-string> $controllers */
    private function loadRoutes(array $controllers): void
    {
        $service = Mockery::mock(NameSpaceFindService::class);
        $service->shouldReceive('getClassesOfNameSpace')->with('Routes')->andReturn($controllers);
        $this->app->instance(NameSpaceFindService::class, $service);
        $path = tempnam(sys_get_temp_dir(), 'eg-r2-');
        config(['eg_r2.route_path' => $path, 'eg_r2.namespaces' => ['api' => 'Routes']]);

        try {
            $this->artisan('eg-r2:generate-route')->assertSuccessful();
            require $path;
        } finally {
            unlink($path);
        }
    }
}
