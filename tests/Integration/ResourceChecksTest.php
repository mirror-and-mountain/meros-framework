<?php

namespace MM\Meros\Tests\Integration;

use Illuminate\Support\Facades\Route;
use Livewire\Component;
use Livewire\Livewire;
use MM\Meros\Facades\Framework;
use MM\Meros\Facades\Theme;
use MM\Meros\Support\ProviderResources;
use MM\Meros\Testing\FeatureChecks;
use MM\Meros\Testing\ResourceChecks;
use MM\Meros\Testing\WordPressTestCase;
use PHPUnit\Framework\AssertionFailedError;

/**
 * Tests native resource ownership, overwritten registrations and safe compilation.
 */
final class ResourceChecksTest extends WordPressTestCase
{
    /**
     * Record a route without a provider prefix and detect a missing controller method.
     *
     * @return void
     */
    public function test_route_checks_use_registration_ownership_and_validate_handlers(): void
    {
        app(ProviderResources::class)->capture(Theme::get(), function (): void {
            Route::get('shipping-check', [ShippingController::class, 'show'])->name('shipping.check')->middleware('web');
        });
        $this->app['router']->getRoutes()->refreshNameLookups();
        $features = FeatureChecks::discover('routes', 'theme');
        $selected = FeatureChecks::select($features, 'shipping.check');
        $feature = reset($selected);
        $this->assertSame(Theme::get(), $feature->getProvider());
        ResourceChecks::assertRoute($feature);
        $route = $feature->details['route'];
        $route->setAction([...$route->getAction(), 'uses' => ShippingController::class . '@missing']);
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('getAction does not match');
        ResourceChecks::assertRoute($feature);
    }

    /**
     * Preserve replaced declarations so a provider collision cannot silently disappear.
     *
     * @return void
     */
    public function test_route_checks_detect_cross_provider_overwrites(): void
    {
        $tracker = app(ProviderResources::class);
        $tracker->capture(Theme::get(), fn () => Route::get('shipping-collision', fn () => 'Theme')->name('theme.shipping'));
        $tracker->capture(Framework::get(), fn () => Route::get('shipping-collision', fn () => 'Framework')->name('framework.shipping'));
        $selected = FeatureChecks::select(FeatureChecks::discover('routes', 'theme'), 'theme.shipping');
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Route was replaced or removed');
        ResourceChecks::assertRoute(reset($selected));
    }

    /**
     * Reject a declared middleware alias that the router cannot resolve.
     *
     * @return void
     */
    public function test_route_checks_reject_unresolved_middleware_without_dispatch(): void
    {
        $called = false;
        app(ProviderResources::class)->capture(Theme::get(), function () use (&$called): void {
            Route::get('shipping-middleware', function () use (&$called): void {
                $called = true;
            })->middleware('missing_shipping_middleware');
        });
        $selected = FeatureChecks::select(FeatureChecks::discover('routes', 'theme'), 'GET|HEAD /shipping-middleware');
        try {
            ResourceChecks::assertRoute(reset($selected));
            $this->fail('An unresolved middleware must fail.');
        } catch (AssertionFailedError $error) {
            $this->assertStringContainsString('does not resolve to a handler', $error->getMessage());
        }
        $this->assertFalse($called);
    }

    /**
     * Reject a declared missing handler and an unresolved Livewire page component.
     *
     * @return void
     */
    public function test_route_checks_reject_invalid_declared_handlers(): void
    {
        app(ProviderResources::class)->capture(Theme::get(), function (): void {
            Route::get('shipping-missing-method', [ShippingController::class, 'missing']);
            Route::livewire('shipping-missing-component', 'missing-shipping-component');
        });
        foreach (['GET|HEAD /shipping-missing-method' => 'controller method', 'GET|HEAD /shipping-missing-component' => 'component does not resolve'] as $name => $message) {
            $selected = FeatureChecks::select(FeatureChecks::discover('routes', 'theme'), $name);
            try {
                ResourceChecks::assertRoute(reset($selected));
                $this->fail('An invalid declared handler must fail.');
            } catch (AssertionFailedError $error) {
                $this->assertStringContainsString($message, $error->getMessage());
            }
        }
    }

    /**
     * Preserve native parameter constraints, not only action and URI metadata.
     *
     * @return void
     */
    public function test_route_checks_detect_changed_parameter_constraints(): void
    {
        app(ProviderResources::class)->capture(Theme::get(), fn () => Route::get('shipping/{id}', fn () => null)->whereNumber('id'));
        $selected = FeatureChecks::select(FeatureChecks::discover('routes', 'theme'), 'GET|HEAD /shipping/{id}');
        $feature = reset($selected);
        $feature->details['route']->where('id', '[a-z]+');
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('parameter constraints do not match');
        ResourceChecks::assertRoute($feature);
    }

    /**
     * Do not attribute resources registered by an inner provider to its enclosing provider.
     *
     * @return void
     */
    public function test_nested_registration_scopes_preserve_resource_ownership(): void
    {
        $path = $this->directory . '/nested-views';
        $this->files->ensureDirectoryExists($path);
        $this->files->put($path . '/contact.blade.php', '<p>Shipping</p>');
        $tracker = app(ProviderResources::class);
        $tracker->capture(Theme::get(), fn () => $tracker->capture(Framework::get(), function () use ($path): void {
            app('view')->addNamespace('nested-shipping', $path);
            Livewire::component('nested-shipping-component', ShippingComponent::class);
        }));
        foreach (['views' => 'nested-shipping::contact', 'livewire' => 'nested-shipping-component'] as $category => $name) {
            $framework = FeatureChecks::select(FeatureChecks::discover($category, 'framework'), $name);
            $this->assertSame(Framework::get(), reset($framework)->getProvider());
            $theme = array_filter(FeatureChecks::discover($category, 'theme'), fn ($feature) => $feature->getIdentifier() === $name);
            $this->assertSame([], $theme);
        }
    }

    /**
     * Compile a data-dependent view without rendering, then detect invalid compiled PHP.
     *
     * @return void
     */
    public function test_view_checks_compile_without_rendering_and_detect_invalid_php(): void
    {
        $path = $this->directory . '/shipping-views';
        $this->files->ensureDirectoryExists($path);
        $this->files->put($path . '/contact.blade.php', '<p>{{ $requiredShippingData }}</p>');
        app(ProviderResources::class)->capture(Theme::get(), fn () => app('view')->addNamespace('shipping', $path));
        $selected = FeatureChecks::select(FeatureChecks::discover('views', 'theme'), 'shipping::contact');
        $feature = reset($selected);
        ResourceChecks::assertView($feature);
        $this->files->put($path . '/contact.blade.php', '@php if ( @endphp');
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('View PHP syntax check failed');
        ResourceChecks::assertView($feature);
    }

    /**
     * Allow registered override paths while preserving one native view identifier.
     *
     * @return void
     */
    public function test_view_checks_validate_the_resolved_override_and_namespace(): void
    {
        $base = $this->directory . '/shipping-base';
        $override = $this->directory . '/shipping-override';
        foreach ([$base, $override] as $path) {
            $this->files->ensureDirectoryExists($path);
            $this->files->put($path . '/contact.blade.php', '<p>Shipping</p>');
        }
        app(ProviderResources::class)->capture(Theme::get(), fn () => app('view')->addNamespace('shipping', [$override, $base]));
        $selected = FeatureChecks::select(FeatureChecks::discover('views', 'theme'), 'contact');
        $this->assertCount(1, $selected);
        $this->assertSame($override . '/contact.blade.php', app('view')->getFinder()->find('shipping::contact'));
        ResourceChecks::assertView(reset($selected));
        app('view')->replaceNamespace('shipping', [$base]);
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('no longer includes its declared path');
        ResourceChecks::assertView(reset($selected));
    }

    /**
     * Resolve an explicitly registered class alias without constructing or mounting it.
     *
     * @return void
     */
    public function test_livewire_checks_do_not_construct_or_mount_components(): void
    {
        ShippingComponent::$constructed = false;
        app(ProviderResources::class)->capture(Theme::get(), fn () => Livewire::component('shipping-component', ShippingComponent::class));
        $selected = FeatureChecks::select(FeatureChecks::discover('livewire', 'theme'), 'shipping-component');
        ResourceChecks::assertLivewire(reset($selected));
        $this->assertFalse(ShippingComponent::$constructed);
        Livewire::component('shipping-component', ShippingController::class);
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('does not resolve to its declared class');
        ResourceChecks::assertLivewire(reset($selected));
    }

    /**
     * Check real framework namespace discovery and detect a changed native namespace.
     *
     * @return void
     */
    public function test_livewire_checks_detect_broken_namespace_registration(): void
    {
        $selected = FeatureChecks::select(FeatureChecks::discover('livewire', 'framework'), 'meros::form-builder');
        ResourceChecks::assertLivewire(reset($selected));
        Livewire::addNamespace('meros', classNamespace: 'Missing\\ShippingComponents');
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('namespace configuration does not match');
        ResourceChecks::assertLivewire(reset($selected));
    }

    /**
     * Resolve single/multi-file namespace components and aliases without evaluating anonymous classes.
     *
     * @return void
     */
    public function test_livewire_view_components_resolve_and_compile_without_execution(): void
    {
        $path = $this->directory . '/shipping-livewire';
        $this->files->ensureDirectoryExists($path . '/multi');
        $class = '<?php new class extends \Livewire\Component { public function __construct() { throw new \RuntimeException("Do not instantiate"); } }; ?>';
        $this->files->put($path . '/single.blade.php', $class . '<p>{{ $requiredShippingData }}</p>');
        $this->files->put($path . '/multi/multi.php', $class);
        $this->files->put($path . '/multi/multi.blade.php', '<p>{{ $requiredShippingData }}</p>');
        app(ProviderResources::class)->capture(Theme::get(), function () use ($path): void {
            Livewire::addNamespace('shipping-files', viewPath: $path);
            Livewire::addComponent('shipping-file-alias', viewPath: $path . '/single.blade.php');
            Livewire::addComponent('shipping-multi-alias', viewPath: $path . '/multi');
        });
        foreach (['shipping-files::single', 'shipping-files::multi', 'shipping-file-alias', 'shipping-multi-alias'] as $name) {
            $selected = FeatureChecks::select(FeatureChecks::discover('livewire', 'theme'), $name);
            ResourceChecks::assertLivewire(reset($selected));
        }
        Livewire::addNamespace('shipping-files', viewPath: $path . '/missing');
        $selected = FeatureChecks::select(FeatureChecks::discover('livewire', 'theme'), 'shipping-files::single');
        try {
            ResourceChecks::assertLivewire(reset($selected));
            $this->fail('A changed source namespace must fail.');
        } catch (AssertionFailedError $error) {
            $this->assertStringContainsString('does not resolve to its declared source', $error->getMessage());
        }
        Livewire::addNamespace('shipping-files', viewPath: $path);
        $selected = FeatureChecks::select(FeatureChecks::discover('livewire', 'theme'), 'shipping-files::multi');
        $this->files->put($path . '/multi/multi.php', '<?php if (');
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('View PHP syntax check failed');
        ResourceChecks::assertLivewire(reset($selected));
    }
}

class ShippingController
{
    /**
     * Provide a valid controller method without executing a request in the test.
     *
     * @return string
     */
    public function show(): string
    {
        return 'Shipping';
    }
}

class ShippingComponent extends Component
{
    public static bool $constructed = false;

    /**
     * Make accidental component construction observable.
     *
     * @return void
     */
    public function __construct()
    {
        self::$constructed = true;
    }

    /**
     * Provide a render method that registration checks must never call.
     *
     * @return string
     */
    public function render(): string
    {
        throw new \RuntimeException('Registration checks must not render components.');
    }
}
