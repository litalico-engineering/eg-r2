<?php
declare(strict_types=1);

namespace Litalico\EgR2\Services;

use const JSON_THROW_ON_ERROR;
use Composer\Autoload\ClassLoader;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;
use function array_keys;
use function array_merge_recursive;
use function str_starts_with;

class NameSpaceFindService
{
    public const DEFAULT_NAMESPACE = 'global';

    private ClassLoader $loader;

    /** @var array<string, string|list<string>> */
    private array $directories;

    public function __construct()
    {
        $this->traverseClasses();
    }

    public function traverseClasses(): void
    {
        $loader = require base_path('vendor/autoload.php');
        if (!$loader instanceof ClassLoader) {
            throw new RuntimeException('Invalid Composer autoloader.');
        }
        $this->loader = $loader;
        $json = (new Filesystem())->get(base_path('composer.json'));
        /** @var array<string, array{'psr-4'?: array<string, string|list<string>>}> $composer */
        $composer = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        /** @var array<string, string|list<string>> $directories */
        $directories = array_merge_recursive($composer['autoload']['psr-4'] ?? [], $composer['autoload-dev']['psr-4'] ?? []);
        $this->directories = $directories;
    }

    /** @return list<class-string> */
    private function discover(string $namespace): array
    {
        $classes = [];
        foreach ($this->loader->getClassMap() as $class => $file) {
            if (!str_starts_with($class, $namespace) || !is_file($file)) {
                continue;
            }
            foreach (array_keys($this->directories) as $prefix) {
                if ($prefix === '' || !str_starts_with($class, $prefix)) {
                    continue;
                }
                $classes[$class] = $class;

                break;
            }
        }

        $scanner = new Psr4ClassFinder($this->loader);
        foreach ($scanner->find($this->directories, $namespace) as $class) {
            $classes[$class] = $class;
        }
        ksort($classes);

        return array_values(array_filter($classes, class_exists(...)));
    }

    /** @return string[] */
    public function getNameSpaces(): array
    {
        $namespaces = [];
        foreach ($this->discover('') as $class) {
            $namespace = (new ReflectionClass($class))->getNamespaceName();
            $namespaces[$namespace === '' ? self::DEFAULT_NAMESPACE : $namespace] = true;
        }

        return array_keys($namespaces);
    }

    /** @return list<class-string> */
    public function getClassesOfNameSpace(string $namespace): array
    {
        $classes = $this->discover(rtrim($namespace, '\\') . '\\');
        if ($classes === []) {
            throw new InvalidArgumentException("The Namespace {$namespace} does not exist.");
        }

        return $classes;
    }
}
