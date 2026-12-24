<?php
declare(strict_types=1);

namespace Litalico\EgR2\Console\Commands;

use BackedEnum;
use Illuminate\Console\Command;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Litalico\EgR2\Services\NameSpaceFindService;
use Nette\PhpGenerator\Closure;
use Nette\PhpGenerator\Literal;
use Nette\PhpGenerator\PhpFile;
use Nette\PhpGenerator\PsrPrinter;
use OpenApi\Annotations\Operation;
use OpenApi\Generator;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use function array_fill;
use function array_filter;
use function array_key_exists;
use function array_map;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function trim;

/**
 * @package Litalico\EgR2\Console\Commands
 */
class GenerateRoute extends Command
{
    private const AND_DELIMITER = '&&';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'eg-r2:generate-route';

    /**
     * @inheritDoc
     */
    protected $description = 'Generate routing file from OpenAPI specifications.';

    /**
     * Create a new command instance.
     *
     * @param NameSpaceFindService $nameSpaceFindService
     */
    public function __construct(private readonly NameSpaceFindService $nameSpaceFindService)
    {
        parent::__construct();
    }

    /**
     * Executes the console command. This method generates a routing file from OpenAPI specifications.
     *
     * @return int
     * @throws ReflectionException
     */
    public function handle(): int
    {
        $file = new PhpFile();
        $file->addComment('This file is auto-generated.');
        $file->setStrictTypes();
        $file->addUse(Route::class);

        $output = (string) $file;

        $namespaces = config('eg_r2.namespaces', []);
        if (is_array($namespaces) === false) {
            $message = sprintf('Invalid configuration namespace. namespace: %s', var_export($namespaces, true));
            $this->error($message);

            throw new RuntimeException($message);
        }

        $groups = [];
        foreach ($namespaces as $group => $namespaceName) {
            if (!is_string($namespaceName)) {
                $message = sprintf('Invalid configuration namespace. namespace: %s', var_export($namespaces, true));
                $this->error($message);

                throw new RuntimeException($message);
            }
            $namespaceName = rtrim($namespaceName, '\\');
            if ($namespaceName === '' || array_key_exists($namespaceName, $groups)) {
                continue;
            }
            $groups[$namespaceName] = is_string($group) ? $this->normalizeRouteNameGroup($group) : '';
        }

        $names = [];
        foreach ($groups as $namespaceName => $group) {
            $controllers = $this->nameSpaceFindService->getClassesOfNameSpace($namespaceName);
            foreach (array_keys($groups) as $child) {
                if (!str_starts_with($child, $namespaceName . '\\')) {
                    continue;
                }
                $controllers = array_values(array_filter($controllers, static fn (string $class): bool => !str_starts_with($class, $child . '\\')));
            }

            $closure = new Closure();
            $bodies = $this->generateRoutes($controllers, $group, $names);
            if ($bodies === '') {
                continue;
            }
            $closure->setBody($bodies);
            $printClosure = (new PsrPrinter)->printClosure($closure);
            $literal = new Literal("Route::as(?)->group({$printClosure});\n", [$group]);

            $output .= $literal;
        }

        File::replace($this->getRoutePath(), $output);

        return self::SUCCESS;
    }

    /**
     * Normalizes the route name group prefix for Route::as().
     *
     * Laravel concatenates Route::as() and ->name() literally, so we ensure
     * the group ends with '.' to keep names hierarchical (e.g. api.users.index).
     *
     * @param string $group
     * @return string
     */
    private function normalizeRouteNameGroup(string $group): string
    {
        if ($group === '') {
            return '';
        }

        if (str_ends_with($group, '.')) {
            return $group;
        }

        return "{$group}.";
    }

    /**
     * @param list<class-string> $controllers
     * @param array<string, string> $names
     */
    private function generateRoutes(array $controllers, string $group, array &$names): string
    {
        $batches = [];
        foreach ($controllers as $controller) {
            $reflection = new ReflectionClass($controller);
            if (!$reflection->isInstantiable()) {
                continue;
            }
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($this->registeredByAncestor($reflection, $method, $controllers)) {
                    continue;
                }
                foreach ($method->getAttributes(Operation::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                    $operation = $attribute->newInstance();
                    $action = $method->getName();
                    $name = Generator::isDefault($operation->operationId) ? $action : $operation->operationId;
                    $fullName = $group . $name;
                    $source = "{$controller}::{$action} ({$operation->method} {$operation->path})";
                    if (array_key_exists($fullName, $names)) {
                        throw new RuntimeException("Duplicate route name '{$fullName}' for {$names[$fullName]} and {$source}. Set a unique operationId.");
                    }
                    $names[$fullName] = $source;
                    $middlewares = $this->resolveOperationMiddlewares($operation, $operation->path, $action);
                    $batch = $this->registrationOrder($operation);
                    $batches[$batch][$controller][] = $this->convertOperation($operation, $method, $name, $middlewares);
                }
            }
        }

        $hasHeads = false;
        $bodies = '';
        ksort($batches);
        foreach ($batches as $order => $batch) {
            foreach ($batch as $controller => $operations) {
                $closure = new Closure();
                if (str_ends_with($order, '.head')) {
                    $hasHeads = true;
                    $closure->addUse('heads')->setReference();
                }
                $closure->setBody(implode('', $operations));
                $bodies .= $this->controllerGroup($controller, $closure);
            }
        }
        // Restore the uncached HEAD lookup without changing the compilation order.
        if ($hasHeads) {
            $bodies = '$heads = [];' . "\n" . $bodies;
            $bodies .= 'foreach ($heads as $head) { Route::getRoutes()->add($head); }' . "\n";
        }

        return $bodies;
    }

    private function registrationOrder(Operation $operation): string
    {
        // Lexical order puts static segments before templates at the first difference.
        $order = '';
        foreach (explode('/', trim($operation->path, '/')) as $segment) {
            $order .= str_contains($segment, '{') ? 'T' : 'S';
        }

        // The compiled matcher must see explicit HEAD before GET's implicit HEAD.
        return $order . ($operation->method === 'head' ? '.head' : '.other');
    }

    /**
     * @param ReflectionClass<object> $controller
     * @param list<class-string> $controllers
     */
    private function registeredByAncestor(ReflectionClass $controller, ReflectionMethod $method, array $controllers): bool
    {
        $declaring = $method->getDeclaringClass()->getName();
        while ($controller->getName() !== $declaring && ($controller = $controller->getParentClass()) !== false) {
            if ($controller->isInstantiable() && in_array($controller->getName(), $controllers, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param class-string $controller The fully qualified class name of the controller.
     */
    private function controllerGroup(string $controller, Closure $closure): Literal
    {
        $printClosure = (new PsrPrinter)->printClosure($closure);
        // ? is the target of replacement, so escape
        $printClosure = str_replace('?', '\?', $printClosure);

        return new Literal("Route::controller(?)->group({$printClosure});\n", [$controller]);
    }

    /**
     * @param Operation $operation
     * @param ReflectionMethod $method
     * @param list<string> $middlewares
     * @return Literal
     */
    private function convertOperation(Operation $operation, ReflectionMethod $method, string $name, array $middlewares): Literal
    {
        $action = $method->getName();
        $path = $operation->path;
        if (($operation->x['OptionalPathParameter'] ?? false) === true && str_contains($path, '{')) {
            $arguments = [];
            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof ReflectionNamedType && !$type->isBuiltin()
                    && !is_a($type->getName(), UrlRoutable::class, true)
                    && !is_a($type->getName(), BackedEnum::class, true)) {
                    continue;
                }
                $arguments[] = $parameter;
            }
            $segments = explode('/', rtrim($path, '/'));
            $position = substr_count($path, '{') - 1;
            for ($i = count($segments) - 1; $i >= 0; --$i, --$position) {
                if (!array_key_exists($position, $arguments) || !$arguments[$position]->isOptional()
                    || !preg_match('/^\{([^{}]+)\}$/', $segments[$i], $matches)) {
                    break;
                }
                $segments[$i] = '{' . $matches[1] . '\?}';
            }
            $path = implode('/', $segments);
        }

        $literal = match ($operation->method) {
            'head' => '$heads[] = Route::match([\'HEAD\'],?,?)->name(?)',
            'trace', 'query' => "Route::match(['" . strtoupper($operation->method) . "'],?,?)->name(?)",
            default => "Route::{$operation->method}(?,?)->name(?)",
        };
        $arguments = [$path, $action, $name];

        if ($middlewares !== []) {
            $placeholders = implode(',', array_fill(0, count($middlewares), '?'));
            $literal .= "->middleware([{$placeholders}])";
            $arguments = [...$arguments, ...$middlewares];
        }

        $literal .= ";\n";

        return new Literal($literal, $arguments);
    }

    /**
     * @param Operation $operation
     * @param string $path
     * @param string $action
     * @return list<string>
     */
    private function resolveOperationMiddlewares(Operation $operation, string $path, string $action): array
    {
        $operationSecurity = $operation->security;
        if (Generator::isDefault($operationSecurity)) {
            return [];
        }
        $requirements = $this->normalizeSecurityRequirements($operationSecurity);

        if ($requirements === []) {
            return [];
        }

        return $this->convertSecurityRequirementsToMiddlewares($requirements, $path, $action);
    }

    /**
     * @param array<mixed, mixed> $requirements
     * @return list<array<string, array<int, string>>>
     */
    private function normalizeSecurityRequirements(array $requirements): array
    {
        $normalized = [];
        foreach ($requirements as $requirement) {
            if (!is_array($requirement)) {
                continue;
            }

            $normalizedRequirement = [];
            foreach ($requirement as $scheme => $scopes) {
                if (!is_string($scheme)) {
                    continue;
                }
                if (str_contains($scheme, self::AND_DELIMITER)) {
                    throw new RuntimeException(sprintf('Security scheme name must not include "%s": %s', self::AND_DELIMITER, $scheme));
                }

                $normalizedRequirement[$scheme] = $this->normalizeScopes($scopes);
            }

            if ($requirement === [] || $normalizedRequirement !== []) {
                $normalized[] = $normalizedRequirement;
            }
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private function normalizeScopes(mixed $scopes): array
    {
        if (!is_array($scopes)) {
            return [];
        }

        /** @var list<string> $normalized */
        $normalized = array_values(array_filter(array_map(static fn (mixed $scope): ?string => is_string($scope) ? $scope : null, $scopes)));

        return $normalized;
    }

    /**
     * @param list<array<string, array<int, string>>> $requirements
     * @param string $path
     * @param string $action
     * @return list<string>
     */
    private function convertSecurityRequirementsToMiddlewares(array $requirements, string $path, string $action): array
    {
        if (count($requirements) > 1) {
            $policy = config('eg_r2.security.multiple_requirements_policy', 'warning_skip');
            if ($policy === 'warning_skip') {
                $this->warn(sprintf('OpenAPI security has multiple requirement objects at %s::%s. Skipping middleware generation.', $path, $action));

                return [];
            }
            if ($policy === 'warning_first') {
                $this->warn(sprintf('OpenAPI security has multiple requirement objects at %s::%s. Using only the first requirement object.', $path, $action));
                $requirements = [$requirements[0]];
            } elseif ($policy === 'error') {
                throw new RuntimeException(sprintf('OpenAPI security with multiple requirement objects at %s::%s is not supported by current middleware mapping policy.', $path, $action));
            } else {
                throw new RuntimeException(sprintf('Invalid multiple_requirements_policy: %s', var_export($policy, true)));
            }
        }

        return $this->convertSingleRequirementToMiddlewares($requirements[0], $path, $action);
    }

    /**
     * @param array<string, array<int, string>> $requirement
     * @param string $path
     * @param string $action
     * @return list<string>
     */
    private function convertSingleRequirementToMiddlewares(array $requirement, string $path, string $action): array
    {
        $rawMapping = config('eg_r2.security.mapping', []);
        if (!is_array($rawMapping)) {
            throw new RuntimeException('Invalid configuration. eg_r2.security.mapping must be an array.');
        }

        /** @var array<string, string|array<mixed, mixed>> $mapping */
        $mapping = $rawMapping;

        // Iterate mapping order, not requirement order, to ensure stable middleware execution order
        $middlewares = [];
        $processedSchemes = [];

        if (count($requirement) > 1) {
            $compositeValue = $this->findCompositeMapping($requirement, $mapping);
            if ($compositeValue !== null) {
                $scopes = [];
                foreach ($requirement as $schemeScopes) {
                    foreach ($schemeScopes as $scope) {
                        if (!in_array($scope, $scopes, true)) {
                            $scopes[] = $scope;
                        }
                    }
                }

                return $this->convertMappingToMiddlewares($compositeValue, $scopes);
            }
        }

        // Process schemes in mapping order, not requirement order
        foreach ($mapping as $key => $value) {
            if (str_contains($key, self::AND_DELIMITER)) {
                continue;
            }

            if (!array_key_exists($key, $requirement)) {
                continue;
            }

            $middlewares = [...$middlewares, ...$this->convertMappingToMiddlewares($value, array_values($requirement[$key]))];
            $processedSchemes[] = $key;
        }

        // Check for undefined schemes in requirement
        foreach (array_keys($requirement) as $scheme) {
            if (!in_array($scheme, $processedSchemes, true)) {
                $this->handleUndefinedScheme($scheme, $path, $action);
            }
        }

        return $middlewares;
    }

    /**
     * @param array<string, array<int, string>> $requirement
     * @param array<string, string|array<mixed, mixed>> $mapping
     * @return string|array<mixed, mixed>|null
     */
    private function findCompositeMapping(array $requirement, array $mapping): string|array|null
    {
        $requirementKey = $this->normalizeCompositeKey(array_keys($requirement));

        foreach ($mapping as $key => $value) {
            if (!str_contains($key, self::AND_DELIMITER)) {
                continue;
            }

            $mappingKey = $this->normalizeCompositeKey(explode(self::AND_DELIMITER, $key));
            if ($mappingKey === $requirementKey) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<int, string> $schemes
     * @return string
     */
    private function normalizeCompositeKey(array $schemes): string
    {
        $normalizedSchemes = [];
        foreach ($schemes as $scheme) {
            $trimmed = trim($scheme);
            if ($trimmed !== '') {
                $normalizedSchemes[] = $trimmed;
            }
        }
        $uniqueSchemes = array_values(array_unique($normalizedSchemes));
        sort($uniqueSchemes);

        return implode(self::AND_DELIMITER, $uniqueSchemes);
    }

    /**
     * @param string|array<mixed, mixed> $mapping
     * @param list<string> $scopes
     * @return list<string>
     */
    private function convertMappingToMiddlewares(string|array $mapping, array $scopes): array
    {
        $mappings = is_string($mapping) ? [$mapping] : $mapping;

        $scopeLiteral = implode(',', $scopes);
        $middlewares = [];

        foreach ($mappings as $middleware) {
            if (!is_string($middleware)) {
                throw new RuntimeException('Invalid middleware mapping. Middleware must be string or list of strings.');
            }

            $middlewares[] = str_replace('{scopes}', $scopeLiteral, $middleware);
        }

        return $middlewares;
    }

    private function handleUndefinedScheme(string $scheme, string $path, string $action): void
    {
        $policy = config('eg_r2.security.undefined_scheme_policy', 'ignore');

        if ($policy === 'ignore') {
            return;
        }
        if ($policy === 'warning') {
            $this->warn(sprintf('OpenAPI security scheme "%s" has no middleware mapping at %s::%s. Skipped.', $scheme, $path, $action));

            return;
        }
        if ($policy === 'error') {
            throw new RuntimeException(sprintf('OpenAPI security scheme "%s" has no middleware mapping at %s::%s.', $scheme, $path, $action));
        }

        throw new RuntimeException(sprintf('Invalid undefined_scheme_policy: %s', var_export($policy, true)));
    }

    /**
     * Returns the path to the route file.
     *
     * @return string
     */
    private function getRoutePath(): string
    {
        /** @var string $path */
        $path = config('eg_r2.route_path', base_path('routes/eg_r2.php'));

        return $path;
    }
}
