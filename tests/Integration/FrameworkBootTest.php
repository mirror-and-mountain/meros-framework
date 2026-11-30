<?php

namespace MM\Meros\Tests\Integration;

use MM\Meros\Facades\Framework;
use MM\Meros\Facades\Theme;
use MM\Meros\Testing\TestTheme;
use MM\Meros\Testing\WordPressTestCase;
use MM\Meros\Testing\FeatureChecks;
use MM\Meros\Foundations\Application;

/**
 * Tests real Framework and theme provider startup and migrations against the WordPress test database.
 */
final class FrameworkBootTest extends WordPressTestCase
{
    /**
     * Boot route registration in the JSON request context required by Meros API routes.
     *
     * @param string[] $providers Additional service providers.
     * @return Application
     */
    protected function createApplication(array $providers = []): Application
    {
        add_action('meros_framework_configured', static function (): void {
            app('request')->headers->set('Accept', 'application/json');
        });
        return parent::createApplication($providers);
    }

    public function test_framework_and_theme_boot_through_real_providers(): void
    {
        $this->assertTrue($this->app->isBooted());
        $this->assertInstanceOf(TestTheme::class, Theme::get());
        $this->assertTrue(Theme::get()->configured);
        $this->assertTrue(did_action('meros_framework_booted') > 0);
        $this->assertSame($this->app['meros.registers.blocks'], $this->app[\MM\Meros\Registers\Components\Blocks::class]);
    }

    public function test_framework_migrations_use_the_wordpress_database(): void
    {
        $this->installProviderTables(Framework::get());
        $this->assertTrue($this->app['db']->connection()->getSchemaBuilder()->hasTable('meros_migrations'));
    }

    /**
     * Check shipped routes, Livewire classes and templates through native registration.
     *
     * @return void
     */
    public function test_framework_application_resources_register_and_compile(): void
    {
        foreach (['routes', 'livewire', 'views'] as $category) {
            $features = FeatureChecks::select(FeatureChecks::discover($category, 'framework'));
            foreach ($features as $feature) {
                FeatureChecks::assertFeature($category, $feature);
            }
        }
    }
}
