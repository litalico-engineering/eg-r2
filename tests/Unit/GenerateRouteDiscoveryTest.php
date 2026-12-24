<?php

declare(strict_types=1);

namespace Tests\Unit;

use const JSON_THROW_ON_ERROR;
use Illuminate\Filesystem\Filesystem;
use Litalico\EgR2\Services\NameSpaceFindService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Discovery\Admin\Deep\UsersController;
use Tests\TestCase;
use function dirname;

class GenerateRouteDiscoveryTest extends TestCase
{
    #[Test]
    public function overlapping_project_mappings_find_each_descendant_once(): void
    {
        $root = sys_get_temp_dir() . '/eg-r2-' . bin2hex(random_bytes(8));
        $files = new Filesystem();
        $files->makeDirectory($root . '/vendor', 0o700, true);

        try {
            $this->app->setBasePath($root);
            $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
            $files->put($root . '/vendor/autoload.php', '<?php return require ' . var_export($autoload, true) . ';');
            symlink(__DIR__ . '/../Fixtures/Discovery', $root . '/controllers');
            $files->put($root . '/composer.json', json_encode([
                'autoload' => ['psr-4' => ['Tests\\Fixtures\\Discovery\\' => ['missing', 'controllers']]],
                'autoload-dev' => ['psr-4' => ['Tests\\Fixtures\\Discovery\\Admin\\' => 'controllers/Admin']],
            ], JSON_THROW_ON_ERROR));
            $finder = new NameSpaceFindService();
            self::assertSame([UsersController::class], $finder->getClassesOfNameSpace('Tests\Fixtures\Discovery\Admin'));
        } finally {
            $files->deleteDirectory($root);
        }
    }

    #[Test]
    public function nested_dev_namespaces_use_the_most_specific_group_once_from_any_directory(): void
    {
        $this->app->setBasePath(dirname(__DIR__, 2));
        $path = tempnam(sys_get_temp_dir(), 'eg-r2-');
        $cwd = getcwd();
        config(['eg_r2.route_path' => $path, 'eg_r2.namespaces' => [
            'api' => 'Tests\Fixtures\Discovery',
            'admin' => 'Tests\Fixtures\Discovery\Admin',
            'duplicate' => 'Tests\Fixtures\Discovery\Admin',
        ]]);

        try {
            chdir(__DIR__);
            $this->artisan('eg-r2:generate-route')->assertSuccessful();
            self::assertSame(1, substr_count((string) file_get_contents($path), '/admin/users'));
            require $path;
        } finally {
            chdir($cwd);
            unlink($path);
        }

        $routes = app('router')->getRoutes();
        $routes->refreshNameLookups();
        self::assertSame('admin/users', $routes->getByName('admin.users')->uri());
        self::assertSame('public', $routes->getByName('api.listing')->uri());
        $this->get('/admin/users')->assertContent('admin users');
        $this->get('/private')->assertNotFound();
        $this->get('/other')->assertNotFound();
    }
}
