<?php

namespace MM\Meros\Scripts;

use MM\Meros\Foundations\Console\Commands\TestCommand;
use MM\Meros\Registers\Packages;

/**
 * Runs reusable feature checks against the active theme's code in isolated WordPress.
 */
final class FeatureTestCommands extends TestCommand
{
    /**
     * Check a setting's native WordPress container registration.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Setting name, or container.name when the name is ambiguous.
     *
     * [--all]
     * : Check every setting in scope instead of a named setting.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function settings(array $args, array $assoc): void
    {
        $this->check('settings', $args, $assoc);
    }

    /**
     * Check native post type registration and declared arguments.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Registered post type handle.
     *
     * [--all]
     * : Check every post type in scope instead of a named post type.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function postTypes(array $args, array $assoc): void
    {
        $this->check('postTypes', $args, $assoc);
    }

    /**
     * Check integration registration and resolution without contacting external services.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Registered identifier, integration class, or unique short class name.
     *
     * [--all]
     * : Check every integration in scope instead of a named integration.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function integrations(array $args, array $assoc): void
    {
        $this->check('integrations', $args, $assoc);
    }

    /**
     * Check provider-owned route registration without dispatching requests.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Route name, or the reported method/URI identifier for an unnamed route.
     *
     * [--all]
     * : Check every route declared by providers in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function routes(array $args, array $assoc): void
    {
        $this->check('routes', $args, $assoc);
    }

    /**
     * Check Livewire class resolution without constructing or mounting components.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Namespaced component name or explicit alias.
     *
     * [--all]
     * : Check every registered class component in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function livewire(array $args, array $assoc): void
    {
        $this->check('livewire', $args, $assoc);
    }

    /**
     * Check native view resolution and compiled PHP syntax without rendering.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Namespaced view name, or an unambiguous short view name.
     *
     * [--all]
     * : Check every view in registered provider namespaces.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function views(array $args, array $assoc): void
    {
        $this->check('views', $args, $assoc);
    }

    /**
     * Check native settings container registration.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Container identifier.
     *
     * [--all]
     * : Check every container in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function settingsContainers(array $args, array $assoc): void
    {
        $this->check('settingsContainers', $args, $assoc);
    }

    /**
     * Check native settings section registration.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Section identifier.
     *
     * [--all]
     * : Check every section in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function settingsSections(array $args, array $assoc): void
    {
        $this->check('settingsSections', $args, $assoc);
    }

    /**
     * Check native settings fields associated with settings.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Setting name or container.name.
     *
     * [--all]
     * : Check every setting with a native field in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function settingsFields(array $args, array $assoc): void
    {
        $this->check('settingsFields', $args, $assoc);
    }

    /**
     * Check native taxonomy registration and post type associations.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Taxonomy handle.
     *
     * [--all]
     * : Check every taxonomy in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function taxonomies(array $args, array $assoc): void
    {
        $this->check('taxonomies', $args, $assoc);
    }

    /**
     * Check post meta items inside their native registered container.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Item name or container.name.
     *
     * [--all]
     * : Check every post meta item in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function postMeta(array $args, array $assoc): void
    {
        $this->check('postMeta', $args, $assoc);
    }

    /**
     * Check native post meta container registration on each post type.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Container identifier.
     *
     * [--all]
     * : Check every post meta container in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function postMetaContainers(array $args, array $assoc): void
    {
        $this->check('postMetaContainers', $args, $assoc);
    }

    /**
     * Check native script/style registration and declared dependencies.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Asset handle, or handle@area when ambiguous.
     *
     * [--all]
     * : Check every asset in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function assets(array $args, array $assoc): void
    {
        $this->check('assets', $args, $assoc);
    }

    /**
     * Check enabled asset groups and explicitly skip disabled groups.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Asset group identifier.
     *
     * [--all]
     * : Check every asset group in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function assetGroups(array $args, array $assoc): void
    {
        $this->check('assetGroups', $args, $assoc);
    }

    /**
     * Check enabled static/dynamic blocks without executing render callbacks.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Block name, native namespace/name, or qualified provider identifier.
     *
     * [--all]
     * : Check every block in scope; disabled blocks are reported as skipped.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function blocks(array $args, array $assoc): void
    {
        $this->check('blocks', $args, $assoc);
    }

    /**
     * Check native admin menu pages and query subpage parent associations.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Page slug.
     *
     * [--all]
     * : Check every page in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function adminPages(array $args, array $assoc): void
    {
        $this->check('adminPages', $args, $assoc);
    }

    /**
     * Check native custom roles and declared capability defaults.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Role handle.
     *
     * [--all]
     * : Check every role in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function roles(array $args, array $assoc): void
    {
        $this->check('roles', $args, $assoc);
    }

    /**
     * Check native custom capability grants.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Capability name.
     *
     * [--all]
     * : Check every capability in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function capabilities(array $args, array $assoc): void
    {
        $this->check('capabilities', $args, $assoc);
    }

    /**
     * Check migration records and physical tables in the isolated database.
     *
     * ## OPTIONS
     *
     * [<name>]
     * : Table name.
     *
     * [--all]
     * : Check every table in scope.
     *
     * [--provider=<handle>]
     * : Scope to theme, framework, or a registered package handle.
     *
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    public function tables(array $args, array $assoc): void
    {
        $this->check('tables', $args, $assoc);
    }

    /**
     * Launch the published feature suite without requiring repository test files.
     *
     * @param string $type Feature check category.
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @return void
     */
    private function check(string $type, array $args, array $assoc): void
    {
        $all = isset($assoc['all']);
        if (count($args) > 1 || ($all === (count($args) === 1)) || (isset($args[0]) && trim($args[0]) === '')) {
            \WP_CLI::error("Specify one {$type} name or --all, but not both.");
        }
        foreach (array_keys($assoc) as $option) {
            if (!in_array($option, ['all', 'provider'], true)) {
                \WP_CLI::error("Unknown feature-check option --{$option}.");
            }
        }
        if (isset($assoc['provider']) && trim((string) $assoc['provider']) === '') {
            \WP_CLI::error('Provider must be theme, framework, or a registered package handle.');
        }
        $root = $this->app->basePath();
        $testing = dirname(__DIR__) . '/testing';
        $this->execute([
            PHP_BINARY, $this->runner($root), '--no-configuration', '--do-not-cache-result',
            '--bootstrap', $testing . '/bootstrap-features.php', '--testdox',
            $testing . '/ProjectFeatureTest.php',
        ], $root, [
            'MEROS_TEST_THEME_ROOT' => $root,
            'MEROS_TEST_FEATURE_TYPE' => $type,
            'MEROS_TEST_FEATURE_NAME' => $args[0] ?? '',
            'MEROS_TEST_FEATURE_PROVIDER' => $assoc['provider'] ?? '',
            'MEROS_TEST_PACKAGE_HANDLES' => json_encode(
                $this->app->make(Packages::class)->all()->map(fn ($package) => $package->getHandle())->values()->all(),
                JSON_THROW_ON_ERROR
            ),
            'MEROS_ENVIRONMENT' => 'false',
        ]);
    }
}
