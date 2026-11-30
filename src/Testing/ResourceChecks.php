<?php

namespace MM\Meros\Testing;

use Closure;
use InvalidArgumentException;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Finder\Finder;
use MM\Meros\Contracts\Providers\FeatureProvider;
use MM\Meros\Support\ProviderResources;
use PHPUnit\Framework\Assert;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Process\Process;

/**
 * Published registration checks for provider-owned routes, views and Livewire components.
 */
final class ResourceChecks
{
    /**
     * Enumerate recorded resources without inferring ownership from their names.
     *
     * @param string $type routes, views or livewire.
     * @param FeatureProvider|null $owner Optional owner scope.
     * @return array<string, ResourceDefinition>
     */
    public static function discover(string $type, ?FeatureProvider $owner): array
    {
        if (!in_array($type, ['routes', 'livewire', 'views'], true)) {
            throw new InvalidArgumentException("Unknown resource category '{$type}'.");
        }
        $register = app(ProviderResources::class);
        $features = [];
        if ($type === 'routes') {
            foreach ($register->routes() as $record) {
                $route = $record['expected'];
                $name = $route->getName() ?? implode('|', $route->methods()) . ' ' . ($route->getDomain() ?? '') . '/' . ltrim($route->uri(), '/');
                $features[] = new ResourceDefinition($record['provider'], $name, $record);
            }
        } elseif ($type === 'views') {
            foreach ($register->views() as $record) {
                foreach ($record['paths'] as $path) {
                    if (!is_dir($path)) {
                        continue;
                    }
                    foreach (File::allFiles($path) as $file) {
                        $relative = str_replace('\\', '/', $file->getRelativePathname());
                        $name = preg_replace('/\.(blade\.php|php|html|css)$/', '', $relative, count: $count);
                        if ($count === 0) {
                            continue;
                        }
                        $features[] = new ResourceDefinition($record['provider'], $record['namespace'] . '::' . str_replace('/', '.', $name), $record);
                    }
                }
            }
        } elseif ($type === 'livewire') {
            foreach ($register->livewireNamespaces() as $record) {
                $configuration = $record['configuration'];
                $path = $configuration['classPath'];
                if (!$path || !is_dir($path)) {
                    continue;
                }
                foreach (File::allFiles($path) as $file) {
                    if ($file->getExtension() !== 'php') {
                        continue;
                    }
                    $relative = substr(str_replace('\\', '/', $file->getRelativePathname()), 0, -4);
                    $class = $configuration['classNamespace'] . '\\' . str_replace('/', '\\', $relative);
                    if (trait_exists($class) || interface_exists($class)
                        || (class_exists($class) && (new ReflectionClass($class))->isAbstract())) {
                        continue;
                    }
                    $name = $record['namespace'] . '::' . implode('.', array_map(Str::kebab(...), explode('/', $relative)));
                    $features[] = new ResourceDefinition($record['provider'], $name, [...$record, 'class' => $class]);
                }
            }
            foreach ($register->livewireAliases() as $record) {
                $features[] = new ResourceDefinition($record['provider'], $record['name'], $record);
            }
            foreach ($register->livewireViews() as $record) {
                if (isset($record['name'])) {
                    $features[] = new ResourceDefinition($record['provider'], $record['name'], $record);
                    continue;
                }
                if (!is_dir($record['path'])) {
                    continue;
                }
                $finder = new Finder();
                $finder->addNamespace($record['namespace'], viewPath: $record['path']);
                foreach (File::allFiles($record['path']) as $file) {
                    if (!str_ends_with($file->getFilename(), '.blade.php')) {
                        continue;
                    }
                    $relative = substr(str_replace('\\', '/', $file->getRelativePathname()), 0, -10);
                    $relative = $finder->normalizeName($relative);
                    $segments = explode('.', $relative);
                    if (count($segments) > 1 && (end($segments) === 'index' || end($segments) === $segments[count($segments) - 2])) {
                        array_pop($segments);
                    }
                    $name = $record['namespace'] . '::' . implode('.', $segments);
                    $source = $finder->resolveMultiFileComponentPath($name) ?? $finder->resolveSingleFileComponentPath($name);
                    if ($source !== $file->getPathname() && $source !== $file->getPath()) {
                        continue;
                    }
                    $features[] = new ResourceDefinition($record['provider'], $name, [...$record, 'path' => $source]);
                }
            }
        }
        $results = [];
        foreach ($features as $feature) {
            if ($owner !== null && $feature->getProvider() !== $owner) {
                continue;
            }
            $label = $feature->getProvider()->getHandle() . '/' . $feature->getIdentifier();
            // View overrides can expose one native name through multiple registered paths.
            if ($type === 'views' && isset($results[$label])) {
                continue;
            }
            if (isset($results[$label])) {
                $label .= '#' . (count($results) + 1);
            }
            $results[$label] = $feature;
        }
        return $results;
    }

    /**
     * Verify route identity, declared configuration, handler and middleware without dispatch.
     *
     * @param ResourceDefinition $feature Recorded route.
     * @return void
     */
    public static function assertRoute(ResourceDefinition $feature): void
    {
        $expected = $feature->details['expected'];
        $route = $feature->details['route'];
        $router = app('router');
        $routes = $router->getRoutes()->getRoutes();
        Assert::assertContains($route, $routes, 'Route was replaced or removed from the router.');
        foreach (['methods', 'uri', 'getDomain', 'getName', 'getAction'] as $method) {
            Assert::assertSame($expected->{$method}(), $route->{$method}(), "Route {$method} does not match its registration.");
        }
        Assert::assertSame($expected->wheres, $route->wheres, 'Route parameter constraints do not match its registration.');
        Assert::assertSame($expected->defaults, $route->defaults, 'Route parameter defaults do not match its registration.');
        foreach ($expected->methods() as $method) {
            $matches = array_filter($routes, fn (Route $candidate) => $candidate->uri() === $expected->uri()
                && $candidate->getDomain() === $expected->getDomain() && in_array($method, $candidate->methods(), true));
            Assert::assertCount(1, $matches, "Route {$method} URI/domain is duplicated.");
        }
        if ($route->getName() !== null) {
            Assert::assertCount(1, array_filter($routes, fn (Route $candidate) => $candidate->getName() === $route->getName()), 'Route name is duplicated.');
            Assert::assertSame($route, $router->getRoutes()->getByName($route->getName()), 'Named route lookup does not resolve to its declaration.');
        }
        $handler = $route->getAction('uses');
        if (!$handler instanceof Closure) {
            Assert::assertIsString($handler, 'Route handler must be a closure or controller action.');
            [$class, $method] = array_pad(explode('@', $handler, 2), 2, '__invoke');
            Assert::assertTrue(class_exists($class), "Route controller '{$class}' does not exist.");
            Assert::assertTrue((new ReflectionClass($class))->isInstantiable(), 'Route controller class is not instantiable.');
            Assert::assertTrue(method_exists($class, $method), "Route controller method '{$method}' does not exist.");
            $reflection = new ReflectionMethod($class, $method);
            Assert::assertTrue($reflection->isPublic() && !$reflection->isAbstract(), 'Route controller method is not callable.');
        }
        foreach ($router->resolveMiddleware($route->middleware()) as $middleware) {
            if ($middleware instanceof Closure) {
                continue;
            }
            Assert::assertIsString($middleware, 'Route middleware must resolve to a class or closure.');
            $class = explode(':', $middleware, 2)[0];
            Assert::assertTrue(class_exists($class) && method_exists($class, 'handle'), "Route middleware '{$class}' does not resolve to a handler.");
            Assert::assertTrue((new ReflectionClass($class))->isInstantiable(), 'Route middleware class is not instantiable.');
            Assert::assertTrue((new ReflectionMethod($class, 'handle'))->isPublic(), 'Route middleware handler is not public.');
        }
        if (($component = $route->getAction('livewire_component')) !== null) {
            Assert::assertIsString($component, 'Livewire page route must reference a component name or class.');
            $finder = app('livewire.finder');
            $class = $finder->resolveClassComponentClassName($component);
            if ($class !== null) {
                Assert::assertTrue(is_subclass_of($class, Component::class), 'Livewire page route does not resolve to a component class.');
            } else {
                Assert::assertNotNull($finder->resolveSingleFileComponentPath($component) ?? $finder->resolveMultiFileComponentPath($component), 'Livewire page route component does not resolve.');
            }
        }
    }

    /**
     * Verify native view resolution and compile/lint without supplying data or rendering.
     *
     * @param ResourceDefinition $feature Recorded view.
     * @return void
     */
    public static function assertView(ResourceDefinition $feature): void
    {
        $finder = app('view')->getFinder();
        $namespace = $feature->details['namespace'];
        $paths = $finder->getHints()[$namespace] ?? [];
        Assert::assertNotEmpty($paths, "View namespace '{$namespace}' is not registered.");
        foreach ($feature->details['paths'] as $path) {
            Assert::assertDirectoryExists($path, 'Declared view namespace directory does not exist.');
            Assert::assertContains($path, $paths, 'View namespace no longer includes its declared path.');
        }
        Assert::assertTrue(app('view')->exists($feature->getIdentifier()), "View '{$feature->getIdentifier()}' does not resolve.");
        self::assertViewFile($finder->find($feature->getIdentifier()));
    }

    /**
     * Compile Blade templates and syntax-check the resulting PHP without executing it.
     *
     * @param string $path Resolved view path.
     * @return void
     */
    private static function assertViewFile(string $path): void
    {
        Assert::assertFileExists($path, 'Resolved view file does not exist.');
        if (str_ends_with($path, '.blade.php')) {
            $compiler = app('blade.compiler');
            try {
                $compiler->compile($path);
            } catch (InvalidArgumentException|\ParseError $error) {
                Assert::fail('View compilation failed: ' . $error->getMessage());
            }
            $path = $compiler->getCompiledPath($path);
        } elseif (!str_ends_with($path, '.php')) {
            return;
        }
        $process = new Process([PHP_BINARY, '-l', $path]);
        $process->run();
        Assert::assertTrue($process->isSuccessful(), 'View PHP syntax check failed: ' . $process->getErrorOutput() . $process->getOutput());
    }

    /**
     * Resolve components without creating instances, mounting or calling render.
     *
     * @param ResourceDefinition $feature Recorded component.
     * @return void
     */
    public static function assertLivewire(ResourceDefinition $feature): void
    {
        $finder = app('livewire.finder');
        if (!isset($feature->details['class'])) {
            Assert::assertNull($finder->resolveClassComponentClassName($feature->getIdentifier()), 'Livewire source is shadowed by a class component.');
            $source = $finder->resolveMultiFileComponentPath($feature->getIdentifier()) ?? $finder->resolveSingleFileComponentPath($feature->getIdentifier());
            Assert::assertSame($feature->details['path'], $source, 'Livewire name does not resolve to its declared source.');
            if (!is_dir($source)) {
                self::assertViewFile($source);
            } else {
                $base = $finder->normalizeName(basename($source));
                self::assertViewFile($source . '/' . $base . '.php');
                self::assertViewFile($source . '/' . $base . '.blade.php');
            }
            return;
        }
        if (isset($feature->details['namespace'])) {
            Assert::assertSame($feature->details['configuration'], $finder->getClassNamespace($feature->details['namespace']), 'Livewire namespace configuration does not match.');
        }
        $class = $finder->resolveClassComponentClassName($feature->getIdentifier());
        Assert::assertSame($feature->details['class'], $class, 'Livewire name does not resolve to its declared class.');
        Assert::assertTrue(is_subclass_of($class, Component::class), 'Resolved class is not a Livewire component.');
        Assert::assertTrue((new ReflectionClass($class))->isInstantiable(), 'Livewire component class is not instantiable.');
        $paths = $finder->resolveClassComponentFilePaths($feature->getIdentifier());
        if ($paths !== null && is_file($paths['view'])) {
            self::assertViewFile($paths['view']);
        } elseif (!method_exists($class, 'render')) {
            Assert::fail('Livewire component has no render method or conventional view.');
        }
    }
}
