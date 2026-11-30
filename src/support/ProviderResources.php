<?php

namespace MM\Meros\Support;

use Illuminate\Routing\Route;
use Livewire\Finder\Finder;
use MM\Meros\Contracts\Providers\FeatureProvider;
use ReflectionProperty;

/**
 * Records native resources inside provider registration scopes, without guessing ownership.
 */
final class ProviderResources
{
    /** @var array<int, array{provider: FeatureProvider, route: Route, expected: Route}> */
    private array $routes = [];

    /** @var array<string, array{provider: FeatureProvider, namespace: string, paths: array}> */
    private array $views = [];

    /** @var array<string, array{provider: FeatureProvider, namespace: string, configuration: array}> */
    private array $livewireNamespaces = [];

    /** @var array<string, array{provider: FeatureProvider, name: string, class: string}> */
    private array $livewireAliases = [];

    /** @var array<string, array{provider: FeatureProvider, path: string, namespace?: string, name?: string}> */
    private array $livewireViews = [];

    /** @var array<string, array{version: int, value: mixed}> */
    private array $claims = [];

    /**
     * Capture declarations made by a provider, retaining overwritten routes for validation.
     *
     * @param FeatureProvider $provider Resource owner.
     * @param callable $callback Registration callback; its return value is preserved.
     * @return mixed
     */
    public function capture(FeatureProvider $provider, callable $callback): mixed
    {
        $router = app('router');
        $beforeRoutes = array_map(spl_object_id(...), $router->getRoutes()->getRoutes());
        $beforeViews = app('view')->getFinder()->getHints();
        $beforeLivewire = $this->livewireState();
        $beforeClaims = $this->claims;
        $result = $callback();

        foreach ($router->getRoutes()->getRoutes() as $route) {
            $id = spl_object_id($route);
            if (!in_array($id, $beforeRoutes, true) && !isset($this->routes[$id])) {
                $this->routes[$id] = ['provider' => $provider, 'route' => $route, 'expected' => clone $route];
            } elseif (($this->routes[$id]['provider'] ?? null) === $provider) {
                $this->routes[$id]['expected'] = clone $route;
            }
        }
        foreach (app('view')->getFinder()->getHints() as $namespace => $paths) {
            if ($this->claimRegistration('views/' . $namespace, $beforeViews[$namespace] ?? null, $paths, $beforeClaims)) {
                $key = $provider->getHandle() . '/' . $namespace;
                $this->views[$key] = ['provider' => $provider, 'namespace' => $namespace, 'paths' => $paths];
            }
        }
        $afterLivewire = $this->livewireState();
        foreach ($afterLivewire['classNamespaces'] as $namespace => $configuration) {
            if ($this->claimRegistration('livewire/classNamespaces/' . $namespace, $beforeLivewire['classNamespaces'][$namespace] ?? null, $configuration, $beforeClaims)) {
                $key = $provider->getHandle() . '/' . $namespace;
                $this->livewireNamespaces[$key] = compact('provider', 'namespace', 'configuration');
            }
        }
        foreach ($afterLivewire['classComponents'] as $name => $class) {
            if ($this->claimRegistration('livewire/classComponents/' . $name, $beforeLivewire['classComponents'][$name] ?? null, $class, $beforeClaims)) {
                $key = $provider->getHandle() . '/' . $name;
                $this->livewireAliases[$key] = compact('provider', 'name', 'class');
            }
        }
        foreach ($afterLivewire['viewNamespaces'] as $namespace => $path) {
            if ($this->claimRegistration('livewire/viewNamespaces/' . $namespace, $beforeLivewire['viewNamespaces'][$namespace] ?? null, $path, $beforeClaims)) {
                $this->livewireViews[$provider->getHandle() . '/namespace:' . $namespace] = compact('provider', 'namespace', 'path');
            }
        }
        foreach ($afterLivewire['viewComponents'] as $name => $path) {
            if ($this->claimRegistration('livewire/viewComponents/' . $name, $beforeLivewire['viewComponents'][$name] ?? null, $path, $beforeClaims)) {
                $this->livewireViews[$provider->getHandle() . '/alias:' . $name] = compact('provider', 'name', 'path');
            }
        }
        return $result;
    }

    /**
     * Claim a changed registration unless an inner scope already recorded its current value.
     *
     * @param string $key Native registry key.
     * @param mixed $before Native value before the callback.
     * @param mixed $after Native value after the callback.
     * @param array<string, array{version: int, value: mixed}> $beforeClaims Claims before the callback.
     * @return bool Whether this scope owns the change.
     */
    private function claimRegistration(string $key, mixed $before, mixed $after, array $beforeClaims): bool
    {
        if ($before === $after) {
            return false;
        }
        $claim = $this->claims[$key] ?? null;
        if ($claim !== null && $claim !== ($beforeClaims[$key] ?? null) && $claim['value'] === $after) {
            return false;
        }
        $this->claims[$key] = ['version' => ($claim['version'] ?? 0) + 1, 'value' => $after];
        return true;
    }

    /**
     * Read Livewire 4's registration maps without constructing or mounting components.
     *
     * @return array{classNamespaces: array, classComponents: array, viewNamespaces: array, viewComponents: array}
     */
    private function livewireState(): array
    {
        $finder = app('livewire.finder');
        // Livewire exposes namespace lookup, but no public enumeration of namespaces or aliases.
        return [
            'classNamespaces' => (new ReflectionProperty(Finder::class, 'classNamespaces'))->getValue($finder),
            'classComponents' => (new ReflectionProperty(Finder::class, 'classComponents'))->getValue($finder),
            'viewNamespaces' => (new ReflectionProperty(Finder::class, 'viewNamespaces'))->getValue($finder),
            'viewComponents' => (new ReflectionProperty(Finder::class, 'viewComponents'))->getValue($finder),
        ];
    }

    /**
     * Return recorded routes, including declarations replaced by another provider.
     *
     * @return array<int, array{provider: FeatureProvider, route: Route, expected: Route}>
     */
    public function routes(): array
    {
        return $this->routes;
    }

    /**
     * Return provider-owned native view namespaces.
     *
     * @return array<string, array{provider: FeatureProvider, namespace: string, paths: array}>
     */
    public function views(): array
    {
        return $this->views;
    }

    /**
     * Return provider-owned Livewire class namespace registrations.
     *
     * @return array<string, array{provider: FeatureProvider, namespace: string, configuration: array}>
     */
    public function livewireNamespaces(): array
    {
        return $this->livewireNamespaces;
    }

    /**
     * Return explicit class aliases registered inside provider scopes.
     *
     * @return array<string, array{provider: FeatureProvider, name: string, class: string}>
     */
    public function livewireAliases(): array
    {
        return $this->livewireAliases;
    }

    /**
     * Return single/multi-file component namespace and alias registrations.
     *
     * @return array<string, array{provider: FeatureProvider, path: string, namespace?: string, name?: string}>
     */
    public function livewireViews(): array
    {
        return $this->livewireViews;
    }
}
