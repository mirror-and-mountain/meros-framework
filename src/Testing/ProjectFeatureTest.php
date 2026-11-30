<?php

namespace MM\Meros\Testing;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use MM\Meros\Contracts\Provider;
use MM\Meros\Foundations\Application;
use PHPUnit\Framework\AssertionFailedError;
use RuntimeException;

/**
 * Runs the published feature assertions against actual project code, not a fixture theme class.
 */
final class ProjectFeatureTest extends WordPressTestCase
{
    /**
     * Boot the project's own functions.php and Loader configuration in the fixture.
     *
     * @param string[] $providers Additional providers are configured by the project bootstrap.
     * @return Application
     */
    protected function createApplication(array $providers = []): Application
    {
        $this->prepareTheme();
        $this->prepareApplication();
        add_action('meros_framework_configured', function (Provider $framework): void {
            $this->app = app();
            $this->installProviderTables($framework);
        });
        $functions = getenv('MEROS_TEST_THEME_ROOT') . '/functions.php';
        if (!is_file($functions)) {
            throw new RuntimeException('The project must bootstrap Meros in functions.php.');
        }
        require $functions;
        do_action('after_setup_theme');
        $app = Application::getInstance();
        if (!$app instanceof Application || $app->basePath() !== $this->directory || !$app->isBooted()) {
            throw new RuntimeException('The project functions.php did not boot Meros in the isolated theme directory.');
        }
        return $app;
    }

    /**
     * Copy configuration and link source dependencies into disposable theme paths.
     *
     * @return void
     */
    protected function prepareTheme(): void
    {
        $root = getenv('MEROS_TEST_THEME_ROOT');
        if (!$root || !is_file($root . '/composer.json') || !is_dir($root . '/vendor')) {
            throw new RuntimeException('Set MEROS_TEST_THEME_ROOT to a theme with installed Composer dependencies.');
        }
        foreach (['app', 'assets', 'database', 'lang', 'parts', 'patterns', 'public', 'resources', 'routes', 'templates', 'vendor'] as $path) {
            if (is_dir($root . '/' . $path)) {
                $this->files->link($root . '/' . $path, $this->directory . '/' . $path);
            }
        }
        foreach ($this->files->glob($root . '/*.php') as $file) {
            $this->files->link($file, $this->directory . '/' . basename($file));
        }
        $this->files->copy($root . '/composer.json', $this->directory . '/composer.json');
        if (is_file($root . '/style.css')) {
            $this->files->copy($root . '/style.css', $this->directory . '/style.css');
        }
        register_theme_directory(dirname($root));
        foreach (['stylesheet', 'template'] as $option) {
            update_option($option, basename($root));
            update_option($option . '_root', dirname($root));
        }
        add_filter('theme_root', fn () => dirname($root));
        if (is_dir($root . '/config')) {
            $this->files->copyDirectory($root . '/config', $this->directory . '/config');
        }
        if (!is_file($this->directory . '/config/theme.php')) {
            throw new RuntimeException('The project must configure its actual theme class in config/theme.php.');
        }
        $this->files->put($this->directory . '/.env', '');
        $handles = json_decode(getenv('MEROS_TEST_PACKAGE_HANDLES') ?: '[]', true, flags: JSON_THROW_ON_ERROR);
        update_option('meros_package_settings', array_fill_keys(array_map(fn ($handle) => $handle . '_enabled', $handles), true));
        // Registration checks do not perform update requests or send web-response headers.
        foreach (['_maybe_update_core', '_maybe_update_plugins', '_maybe_update_themes', 'wp_admin_headers', 'send_frame_options_header'] as $callback) {
            remove_action('admin_init', $callback);
        }
        add_filter('pre_http_request', static function (): never {
            throw new RuntimeException('External WordPress HTTP requests are not allowed during feature checks.');
        });
    }

    /**
     * Preserve project provider configuration while replacing application identity and key.
     *
     * @return array<string, mixed>
     */
    protected function applicationConfiguration(): array
    {
        $path = $this->directory . '/config/app.php';
        $configuration = is_file($path) ? require $path : [];
        if (!is_array($configuration)) {
            throw new RuntimeException('Project config/app.php must return an array.');
        }
        return array_replace($configuration, parent::applicationConfiguration(), [
            'env' => 'testing',
            'url' => home_url(),
            'providers' => [FeatureCheckServices::class, ...($configuration['providers'] ?? [])],
        ]);
    }

    /**
     * Check every selected feature and report named failures without stopping at the first assertion.
     *
     * @return void
     */
    public function test_project_features(): void
    {
        set_current_screen('dashboard');
        do_action('init');
        do_action('admin_init');
        $type = (string) getenv('MEROS_TEST_FEATURE_TYPE');
        if (in_array($type, ['assets', 'assetGroups', 'blocks'], true)) {
            do_action('wp_enqueue_scripts');
            do_action('admin_enqueue_scripts', 'index.php');
            do_action('enqueue_block_assets');
            do_action('enqueue_block_editor_assets');
        }
        if ($type === 'adminPages') {
            wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
            $GLOBALS['menu'] = [];
            $GLOBALS['submenu'] = [];
            do_action('admin_menu', '');
        }
        $features = FeatureChecks::select(
            FeatureChecks::discover($type, (string) getenv('MEROS_TEST_FEATURE_PROVIDER')),
            (string) getenv('MEROS_TEST_FEATURE_NAME')
        );
        $failures = [];
        $checked = 0;
        $skipped = 0;
        foreach ($features as $label => $feature) {
            $reason = FeatureChecks::skipReason($feature);
            if ($reason !== null) {
                $skipped++;
                echo "[SKIP] {$type} {$label}: {$reason}\n";
                continue;
            }
            $checked++;
            try {
                FeatureChecks::assertFeature($type, $feature);
                echo "[PASS] {$type} {$label}\n";
            } catch (AssertionFailedError $error) {
                $failures[] = "{$type} {$label}: " . $error->getMessage();
                echo '[FAIL] ' . end($failures) . "\n";
            }
        }
        echo "{$checked} feature(s) checked, " . count($failures) . " failed, {$skipped} skipped.\n";
        if ($failures !== []) {
            self::fail(implode("\n", $failures));
        }
        if ($checked === 0) {
            self::fail('All selected features were skipped; no native registration checks ran.');
        }
    }
}

/**
 * Prevent framework HTTP, mail and filesystem services from using live project destinations.
 */
final class FeatureCheckServices extends ServiceProvider
{
    /**
     * Override side-effecting services before project and framework providers boot.
     *
     * @return void
     */
    public function register(): void
    {
        if (getenv('MEROS_TEST_FEATURE_TYPE') === 'routes') {
            $this->app->make('request')->headers->set('Accept', 'application/json');
        }
        $this->app['config']->set([
            'cache.default' => 'array',
            'session.driver' => 'array',
            'mail.default' => 'array',
            'mail.mailers.array' => ['transport' => 'array'],
            'queue.default' => 'null',
            'logging.default' => 'single',
            'logging.channels' => ['single' => ['driver' => 'single', 'path' => $this->app->storagePath('logs/meros.log')]],
            'filesystems.default' => 'local',
            'filesystems.disks' => ['local' => ['driver' => 'local', 'root' => $this->app->storagePath('app')]],
        ]);
        Http::preventStrayRequests();
        $this->app->usePaths(['environment' => $this->app->basePath()]);
    }
}
