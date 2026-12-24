<?php
declare(strict_types=1);

namespace Litalico\EgR2\Services;

use const DIRECTORY_SEPARATOR;
use Composer\Autoload\ClassLoader;
use Illuminate\Filesystem\Filesystem;
use function is_dir;
use function str_starts_with;
use function strlen;
use function substr;

/** @internal */
final readonly class Psr4ClassFinder
{
    public function __construct(private ClassLoader $loader)
    {
    }

    /**
     * @param array<string, string|list<string>> $directories
     * @return iterable<string>
     */
    public function find(array $directories, string $namespace): iterable
    {
        foreach ($directories as $prefix => $paths) {
            if (!str_starts_with($namespace, $prefix) && !str_starts_with($prefix, $namespace)) {
                continue;
            }
            $root = strlen($namespace) > strlen($prefix) ? $namespace : $prefix;
            foreach ((array) $paths as $path) {
                $directory = base_path($path) . '/' . str_replace('\\', '/', substr($root, strlen($prefix)));
                if (!is_dir($directory)) {
                    continue;
                }
                foreach ((new Filesystem())->allFiles($directory) as $file) {
                    if ($file->getExtension() !== 'php') {
                        continue;
                    }
                    $class = $root . str_replace(DIRECTORY_SEPARATOR, '\\', substr($file->getRelativePathname(), 0, -4));
                    $resolved = $this->loader->findFile($class);
                    if ($resolved !== false && realpath($resolved) === $file->getRealPath()) {
                        yield $class;
                    }
                }
            }
        }
    }
}
