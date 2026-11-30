<?php

namespace MM\Meros\Testing;

use InvalidArgumentException;
use Illuminate\Support\Facades\File;
use MM\Meros\Contracts\Features\Admin\Page;
use MM\Meros\Contracts\Features\Admin\Setting;
use MM\Meros\Contracts\Features\Admin\SettingsContainer;
use MM\Meros\Contracts\Features\Admin\SettingsSection;
use MM\Meros\Contracts\Features\Assets\Asset;
use MM\Meros\Contracts\Features\Assets\AssetGroup;
use MM\Meros\Contracts\Features\Components\Block;
use MM\Meros\Contracts\Features\Components\DynamicBlock;
use MM\Meros\Contracts\Features\Content\PostType;
use MM\Meros\Contracts\Features\Content\Taxonomy;
use MM\Meros\Contracts\Features\Data\PostMeta;
use MM\Meros\Contracts\Features\Data\PostMetaContainer;
use MM\Meros\Contracts\Features\Data\Table;
use MM\Meros\Contracts\Features\FeatureDefinition;
use MM\Meros\Contracts\Features\Integrations\Integration;
use MM\Meros\Contracts\Features\Security\Capability;
use MM\Meros\Contracts\Features\Security\Role;
use MM\Meros\Contracts\Providers\FeatureProvider;
use MM\Meros\Facades\Framework;
use MM\Meros\Facades\Packages;
use MM\Meros\Facades\Theme;
use MM\Meros\Registers\Admin\SettingsContainers;
use MM\Meros\Registers\Admin\Pages;
use MM\Meros\Registers\Admin\SettingsSections;
use MM\Meros\Registers\Assets\Assets;
use MM\Meros\Registers\Assets\AssetGroups;
use MM\Meros\Registers\Components\Blocks;
use MM\Meros\Registers\Components\DynamicBlocks;
use MM\Meros\Registers\Content\PostTypes;
use MM\Meros\Registers\Content\Taxonomies;
use MM\Meros\Registers\Data\PostMetaContainers;
use MM\Meros\Registers\Data\Tables;
use MM\Meros\Registers\Integrations;
use MM\Meros\Registers\Security\Capabilities;
use MM\Meros\Registers\Security\Roles;
use MM\Meros\Support\SchemaManager;
use PHPUnit\Framework\Assert;

/**
 * Reusable registration assertions for real WordPress theme and package suites.
 */
final class FeatureChecks
{
    public const CATEGORIES = [
        'settings', 'settingsContainers', 'settingsSections', 'settingsFields',
        'postTypes', 'taxonomies', 'postMeta', 'postMetaContainers',
        'assets', 'assetGroups', 'blocks', 'adminPages', 'roles', 'capabilities',
        'tables', 'integrations', 'routes', 'livewire', 'views',
    ];

    /**
     * Discover instantiated features, optionally scoped to their owning provider.
     *
     * @param string $type A category from CATEGORIES.
     * @param string $scope Empty for all providers, theme, framework or a package handle.
     * @return array<string, FeatureDefinition> Display identifiers mapped to features.
     */
    public static function discover(string $type, string $scope = ''): array
    {
        $providers = [Framework::get(), Theme::get(), ...Packages::all()->all()];
        $owner = match ($scope) {
            '' => null,
            'theme' => Theme::get(),
            'framework' => Framework::get(),
            default => Packages::all()->first(fn ($package) => $package->getHandle() === $scope),
        };
        if ($scope !== '' && !$owner instanceof FeatureProvider) {
            throw new InvalidArgumentException("Unknown provider '{$scope}'; use theme, framework or a registered package handle.");
        }
        if (in_array($type, ['routes', 'livewire', 'views'], true)) {
            return ResourceChecks::discover($type, $owner);
        }
        $registers = match ($type) {
            'settings', 'settingsFields', 'settingsContainers' => [SettingsContainers::class],
            'settingsSections' => [SettingsSections::class],
            'postTypes' => [PostTypes::class],
            'taxonomies' => [Taxonomies::class],
            'postMeta', 'postMetaContainers' => [PostMetaContainers::class],
            'assets' => [Assets::class],
            'assetGroups' => [AssetGroups::class],
            'blocks' => [Blocks::class, DynamicBlocks::class],
            'adminPages' => [Pages::class],
            'roles' => [Roles::class],
            'capabilities' => [Capabilities::class],
            'tables' => [Tables::class],
            'integrations' => [Integrations::class],
            default => throw new InvalidArgumentException("Unknown feature category '{$type}'."),
        };
        $features = [];
        foreach ($registers as $class) {
            foreach ($providers as $provider) {
                foreach (app($class)->checkout($provider)->all($provider) as $feature) {
                    if (in_array($type, ['settings', 'settingsFields', 'postMeta'], true)) {
                        foreach ($feature->getItems() as $item) {
                            if ($type !== 'settingsFields' || ($item instanceof Setting && $item->getSettingsField() !== null)) {
                                $features[] = $item;
                            }
                        }
                    } else {
                        $features[] = $feature;
                    }
                }
            }
        }
        $results = [];
        foreach ($features as $feature) {
            if ($owner === null || $feature->getProvider() === $owner) {
                $name = match (true) {
                    $feature instanceof Setting, $feature instanceof PostMeta =>
                        $feature->getContainer()->getName() . '.' . $feature->getName(),
                    $feature instanceof Block => self::blockName($feature),
                    $feature instanceof Asset => $feature->getHandle() . '@' . implode(',', (array) $feature->getArea()),
                    default => $feature->getIdentifier(),
                };
                $label = $feature->getProvider()->getHandle() . '/' . $name;
                if (isset($results[$label]) && $results[$label] !== $feature) {
                    throw new InvalidArgumentException("Duplicate feature '{$label}'.");
                }
                $results[$label] = $feature;
            }
        }
        return $results;
    }

    /**
     * Select all features or one unambiguous name without accepting an empty match.
     *
     * @param array<string, FeatureDefinition> $features Discovered features.
     * @param string $name Empty for all, otherwise a feature identifier or qualified setting name.
     * @return array<string, FeatureDefinition>
     */
    public static function select(array $features, string $name = ''): array
    {
        $matches = $name === '' ? $features : array_filter($features, fn (FeatureDefinition $feature, string $label): bool =>
            $name === $label || $name === $feature->getIdentifier()
                || ($feature instanceof Block && $name === self::blockName($feature))
                || ($feature instanceof Asset && $name === $feature->getHandle() . '@' . implode(',', (array) $feature->getArea()))
                || ($feature instanceof Integration && $name === $feature::class),
            ARRAY_FILTER_USE_BOTH
        );
        if ($name !== '' && $matches === []) {
            $matches = array_filter($features, fn (FeatureDefinition $feature): bool =>
                (($feature instanceof Setting || $feature instanceof PostMeta) && $name === $feature->getContainer()->getName() . '.' . $feature->getName())
                || ($feature instanceof Integration && $name === \Illuminate\Support\Str::snake(class_basename($feature)))
                || ($feature instanceof ResourceDefinition && str_contains($feature->getIdentifier(), '::')
                    && $name === explode('::', $feature->getIdentifier(), 2)[1])
            );
        }
        if ($matches === []) {
            throw new InvalidArgumentException($name === '' ? 'No matching features registered in this scope.' : "No matching feature '{$name}' registered in this scope.");
        }
        if ($name !== '' && count($matches) !== 1) {
            throw new InvalidArgumentException("Feature '{$name}' is ambiguous; use --provider or a qualified identifier: " . implode(', ', array_keys($matches)));
        }
        return $matches;
    }

    /**
     * Verify the setting is included in its native registered WordPress option.
     *
     * @param Setting $setting Instantiated setting.
     * @return void
     */
    public static function assertSetting(Setting $setting): void
    {
        $container = $setting->getContainer();
        Assert::assertInstanceOf(SettingsContainer::class, $container, 'Setting has no settings container.');
        self::assertSettingsContainer($container);
        $items = $container->getItems(true);
        Assert::assertTrue($items->contains(fn ($item) => $item === $setting), 'Setting is not attached to its registered container.');
        $schema = $container->getSchema()['schema']['properties'][$setting->getName()] ?? null;
        Assert::assertNotNull($schema, 'Setting is missing from the container schema.');
        Assert::assertTrue(($schema['default'] ?? null) === $setting->getDefault(), 'Setting default does not match its schema.');
    }

    /**
     * Verify native registration of an option container, including REST exposure.
     *
     * @param SettingsContainer $container Instantiated container.
     * @return void
     */
    public static function assertSettingsContainer(SettingsContainer $container): void
    {
        $name = $container->getName();
        $registered = get_registered_settings()[$name] ?? null;
        Assert::assertNotNull($registered, "WordPress option '{$name}' was not registered during admin_init.");
        Assert::assertTrue(($registered['group'] ?? null) === $container->getOptionGroup(), 'Option group does not match the container.');
        Assert::assertTrue(($registered['type'] ?? null) === 'object', 'WordPress option must register an object container.');
        Assert::assertTrue(($registered['default'] ?? null) === $container->getDefault(), 'Registered container default does not match.');
        Assert::assertTrue(($registered['sanitize_callback'] ?? null) === [$container, 'sanitizeValue'], 'Container sanitisation callback does not match.');
        Assert::assertTrue(has_filter('sanitize_option_' . $name, [$container, 'sanitizeValue']) !== false, 'WordPress sanitisation filter is missing.');
        Assert::assertSame($container->isShownInRest() ? $container->getSchema() : false, $registered['show_in_rest'], 'Container REST schema does not match.');
    }

    /**
     * Check the native field associated with a setting, without rendering it.
     *
     * @param Setting $setting Setting with a configured settings field.
     * @return void
     */
    public static function assertSettingField(Setting $setting): void
    {
        $field = $setting->getSettingsField();
        Assert::assertNotNull($field, 'Setting has no settings-field definition.');
        $identity = $field->getRegistrationIdentity();
        $registered = $GLOBALS['wp_settings_fields'][$identity['page']][$identity['section']][$identity['id']] ?? null;
        Assert::assertNotNull($registered, 'Settings field was not registered in its declared page and section.');
        Assert::assertSame([$field, 'render'], $registered['callback'], 'Settings-field rendering callback does not match.');
    }

    /**
     * Check a native settings section and its rendering callback.
     *
     * @param SettingsSection $section Instantiated section.
     * @return void
     */
    public static function assertSettingsSection(SettingsSection $section): void
    {
        $registered = $GLOBALS['wp_settings_sections'][$section->getPage()][$section->getId()] ?? null;
        Assert::assertNotNull($registered, 'Settings section was not registered on its declared page.');
        Assert::assertSame($section->getTitle(), $registered['title'], 'Settings-section title does not match.');
        Assert::assertSame([$section, 'render'], $registered['callback'], 'Settings-section rendering callback does not match.');
    }

    /**
     * Verify native post meta registration on every declared post type.
     *
     * @param PostMetaContainer $container Instantiated container.
     * @return void
     */
    public static function assertPostMetaContainer(PostMetaContainer $container): void
    {
        Assert::assertNotEmpty($container->getPostTypes(), 'Post meta container must declare post types.');
        foreach ($container->getPostTypes() as $postType) {
            Assert::assertTrue(post_type_exists($postType), "Post meta post type '{$postType}' does not exist.");
            $name = $container->getIdentifier();
            $registered = get_registered_meta_keys('post', $postType)[$name] ?? null;
            Assert::assertNotNull($registered, "Post meta '{$name}' was not registered for '{$postType}'.");
            foreach ($container->getRegistrationArgs() as $key => $value) {
                Assert::assertSame($value, $registered[$key] ?? null, "Post meta argument '{$key}' does not match for '{$postType}'.");
            }
            Assert::assertNotFalse(has_filter("sanitize_post_meta_{$name}_for_{$postType}", [$container, 'sanitizeValue']), 'Post meta sanitisation filter is missing.');
            Assert::assertNotFalse(has_action('save_post_' . $postType, [$container, '__savePost']), 'Post meta save hook is missing.');
        }
    }

    /**
     * Verify an item's membership and schema within its native post meta container.
     *
     * @param PostMeta $item Instantiated post meta item.
     * @return void
     */
    public static function assertPostMeta(PostMeta $item): void
    {
        $container = $item->getContainer();
        Assert::assertInstanceOf(PostMetaContainer::class, $container, 'Post meta item has no post meta container.');
        self::assertPostMetaContainer($container);
        Assert::assertContains($item, $container->getItems(), 'Post meta item is missing from its container.');
        $schema = $container->getSchema()['schema']['properties'][$item->getName()] ?? null;
        Assert::assertNotNull($schema, 'Post meta item is missing from the container schema.');
        Assert::assertSame(explode('.', $item->getDataType())[0], $schema['type'], 'Post meta item schema type does not match.');
        Assert::assertSame($item->getDefault(), $schema['default'] ?? null, 'Post meta item schema default does not match.');
    }

    /**
     * Verify taxonomy properties and native post type associations.
     *
     * @param Taxonomy $taxonomy Instantiated taxonomy.
     * @return void
     */
    public static function assertTaxonomy(Taxonomy $taxonomy): void
    {
        $handle = $taxonomy->getHandle();
        $registered = get_taxonomy($handle);
        Assert::assertInstanceOf(\WP_Taxonomy::class, $registered, "Taxonomy '{$handle}' was not registered during init.");
        if (!$taxonomy->isCore()) {
            $args = array_merge($taxonomy->getArgs(), ['description' => $taxonomy->getDescription()]);
            $expected = new \WP_Taxonomy($handle, $taxonomy->getPostTypes(), $args);
            foreach ($args as $key => $value) {
                $property = $key === 'capabilities' ? 'cap' : $key;
                Assert::assertTrue(property_exists($registered, $property) && property_exists($expected, $property), "Taxonomy argument '{$key}' has no registered property.");
                Assert::assertEquals($expected->{$property}, $registered->{$property}, "Taxonomy argument '{$key}' does not match.");
            }
        }
        foreach ($taxonomy->getPostTypes() as $postType) {
            Assert::assertTrue(post_type_exists($postType) && is_object_in_taxonomy($postType, $handle), "Taxonomy '{$handle}' is not attached to '{$postType}'.");
        }
    }

    /**
     * Verify an asset's native registration, dependency handles and scheduled enqueue.
     *
     * @param Asset $asset Instantiated asset after registration/enqueue hooks have run.
     * @return void
     */
    public static function assertAsset(Asset $asset): void
    {
        Assert::assertContains($asset->getType(), ['script', 'style'], 'Asset type must be script or style.');
        Assert::assertNotEmpty($asset->getHandle(), 'Asset handle must not be empty.');
        $registry = $asset->isScript() ? wp_scripts() : wp_styles();
        $registered = $registry->registered[$asset->getHandle()] ?? null;
        Assert::assertNotNull($registered, "Asset '{$asset->getHandle()}' was not registered.");
        $args = $asset->getRegistrationArgs();
        Assert::assertNotEmpty($args['src'], 'Asset source must not be empty.');
        foreach (['src', 'deps', 'ver'] as $key) {
            Assert::assertSame($args[$key], $registered->{$key}, "Asset '{$asset->getHandle()}' argument '{$key}' does not match.");
        }
        if ($asset->getPath() !== '') {
            Assert::assertFileExists($asset->getPath(), 'Local asset file is missing.');
        }
        foreach ($registered->deps as $dependency) {
            Assert::assertArrayHasKey($dependency, $registry->registered, "Asset dependency '{$dependency}' is not registered.");
        }
        if ($asset->isScript()) {
            Assert::assertSame((int) $args['in_footer'], (int) $registry->get_data($asset->getHandle(), 'group'), 'Script footer placement does not match.');
        }
        if ($asset->willBeEnqueued()) {
            Assert::assertContains($asset->getHandle(), $registry->queue, 'Scheduled asset was not enqueued.');
        }
    }

    /**
     * Verify every member of an enabled asset group.
     *
     * @param AssetGroup $group Instantiated enabled group.
     * @return void
     */
    public static function assertAssetGroup(AssetGroup $group): void
    {
        Assert::assertTrue($group->isEnabled(), 'Asset group is disabled; report it as skipped.');
        Assert::assertContains($group->getWhenEnabledAction(), ['register', 'enqueue'], 'Asset group has no registration action.');
        Assert::assertNotEmpty($group->getAssets(), 'Asset group has no assets.');
        foreach ($group->getAssets() as $asset) {
            Assert::assertInstanceOf(Asset::class, $asset, 'Asset group contains an unresolved asset.');
            self::assertAsset($asset);
            if ($group->getWhenEnabledAction() === 'enqueue') {
                Assert::assertTrue($asset->willBeEnqueued(), 'Asset group did not schedule its member for enqueue.');
            }
        }
    }

    /**
     * Resolve the native name from metadata or the code-defined block.
     *
     * @param Block $block Instantiated block.
     * @return string
     */
    private static function blockName(Block $block): string
    {
        if ($block->getPath() === '') {
            return $block->getName();
        }
        $metadata = File::json($block->getPath() . '/block.json');
        if (!is_array($metadata) || !is_string($metadata['name'] ?? null) || $metadata['name'] === '') {
            throw new InvalidArgumentException('Block metadata must declare a non-empty name.');
        }
        return $metadata['name'];
    }

    /**
     * Verify native static/dynamic block registration without invoking rendering.
     *
     * @param Block $block Instantiated enabled block.
     * @return void
     */
    public static function assertBlock(Block $block): void
    {
        Assert::assertTrue($block->isEnabled(), 'Block is disabled; report it as skipped.');
        $name = self::blockName($block);
        $registered = \WP_Block_Type_Registry::get_instance()->get_registered($name);
        Assert::assertInstanceOf(\WP_Block_Type::class, $registered, "Block '{$name}' was not registered during init.");
        $args = $block->getRegistrationArgs();
        if ($block->getPath() !== '') {
            $metadata = File::json($block->getPath() . '/block.json');
            $args = [];
            foreach (['apiVersion', 'title', 'category', 'parent', 'ancestor', 'allowedBlocks', 'icon',
                'description', 'keywords', 'textdomain', 'styles', 'selectors', 'supports',
                'attributes', 'usesContext', 'providesContext', 'blockHooks'] as $key) {
                if (array_key_exists($key, $metadata)) {
                    $args[\Illuminate\Support\Str::snake($key)] = $metadata[$key];
                }
            }
        }
        $expected = new \WP_Block_Type($name, $args);
        foreach ($args as $key => $value) {
            if ($key === 'attributes') {
                foreach ($value as $attribute => $schema) {
                    Assert::assertSame($schema, $registered->attributes[$attribute] ?? null, "Block attribute '{$attribute}' does not match.");
                }
            } else {
                Assert::assertEquals($expected->{$key}, $registered->{$key}, "Block argument '{$key}' does not match.");
            }
        }
        if ($block instanceof DynamicBlock) {
            Assert::assertTrue($registered->is_dynamic(), 'Dynamic block has no native render callback.');
        }
        foreach (['editor_script_handles', 'script_handles', 'view_script_handles',
            'editor_style_handles', 'style_handles', 'view_style_handles'] as $property) {
            $registry = str_contains($property, 'script') ? wp_scripts() : wp_styles();
            foreach ($registered->{$property} as $handle) {
                Assert::assertArrayHasKey($handle, $registry->registered, "Block asset '{$handle}' is not registered.");
            }
        }
    }

    /**
     * Verify native admin menu registration as an administrator, without rendering.
     *
     * @param Page $page Instantiated page.
     * @return void
     */
    public static function assertAdminPage(Page $page): void
    {
        Assert::assertNotEmpty($page->getSlug(), 'Admin page must declare a slug.');
        if ($page->isQuerySubPage()) {
            $parent = $page->getParentPage();
            Assert::assertInstanceOf(Page::class, $parent, 'Query subpage has no parent.');
            Assert::assertSame($page, $parent->getSubPage($page->getSlug()), 'Query subpage is missing from its parent.');
            self::assertAdminPage($parent);
            return;
        }
        $parent = $page->getParentPage()?->getSlug() ?? match ($page->getArea()) {
            'options' => 'options-general.php',
            'tools' => 'tools.php',
            'theme' => 'themes.php',
            'users' => 'users.php',
            default => '',
        };
        $hook = get_plugin_page_hookname($page->getSlug(), $parent);
        Assert::assertNotEmpty($GLOBALS['_registered_pages'][$hook] ?? null, 'Admin page has no native page hook.');
        Assert::assertNotFalse(has_action($hook, [$page, 'render']), 'Admin page rendering callback is missing.');
        $items = $parent === '' ? ($GLOBALS['menu'] ?? []) : ($GLOBALS['submenu'][$parent] ?? []);
        $matches = array_values(array_filter($items, fn ($item) => ($item[2] ?? null) === $page->getSlug()));
        Assert::assertCount(1, $matches, 'Admin page is missing or duplicated in its declared menu.');
        Assert::assertSame($page->getCapability(), $matches[0][1], 'Admin page capability does not match.');
        Assert::assertSame($page->getMenuTitle(), $matches[0][0], 'Admin page menu title does not match.');
        Assert::assertSame($page->getTitle(), $matches[0][3], 'Admin page title does not match.');
    }

    /**
     * Verify a custom role and its declared capability defaults.
     *
     * @param Role $definition Instantiated role.
     * @return void
     */
    public static function assertRole(Role $definition): void
    {
        $role = get_role($definition->getIdentifier());
        Assert::assertInstanceOf(\WP_Role::class, $role, 'Custom role was not registered.');
        foreach ($definition->getEffectiveCapabilities() as $capability => $enabled) {
            Assert::assertSame($enabled, $role->has_cap($capability), "Role capability '{$capability}' does not match its configured grant.");
        }
    }

    /**
     * Verify a custom capability's grants on its declared WordPress roles.
     *
     * @param Capability $capability Instantiated capability.
     * @return void
     */
    public static function assertCapability(Capability $capability): void
    {
        $settings = Role::getSettings()['role_capabilities'] ?? [];
        foreach (array_unique(['administrator', ...$capability->getRoles()]) as $handle) {
            $role = get_role($handle);
            Assert::assertInstanceOf(\WP_Role::class, $role, "Capability role '{$handle}' does not exist.");
            $override = $settings[$handle][$capability->getIdentifier()] ?? null;
            $expected = $handle !== 'administrator' && $capability->isUserConfigurable()
                && $capability->isAssignableToDefaultRoles() && is_bool($override) ? $override : true;
            Assert::assertSame($expected, $role->has_cap($capability->getIdentifier()), "Capability '{$capability->getIdentifier()}' grant is incorrect for '{$handle}'.");
        }
    }

    /**
     * Verify a table's migration record and physical table in the isolated database.
     *
     * @param Table $table Instantiated table.
     * @return void
     */
    public static function assertTable(Table $table): void
    {
        Assert::assertTrue(SchemaManager::hasTable($table->getName(), $table->getConnection()), "Physical table '{$table->getName()}' is missing.");
        Assert::assertNotNull(SchemaManager::getTableCreationRecord($table->getName()), "Table '{$table->getName()}' has no installed migration record.");
        Assert::assertSame('', $table->getLastError(), 'Table migration reported an error.');
        foreach ($table->getUpdates() as $name => $update) {
            Assert::assertTrue($table->isInstalled($name), "Table update '{$name}' was not applied.");
        }
    }

    /**
     * Explain intentionally disabled or inactive registrations without counting a pass.
     *
     * @param FeatureDefinition $feature Selected feature.
     * @return string|null Skip reason, or null when native assertions must run.
     */
    public static function skipReason(FeatureDefinition $feature): ?string
    {
        if (($feature instanceof Block || $feature instanceof AssetGroup) && !$feature->isEnabled()) {
            return 'Disabled by its switch default in the isolated fixture.';
        }
        if ($feature instanceof SettingsContainer && $feature->getItems() === []) {
            return 'Empty settings container; no settings are defined.';
        }
        if ($feature instanceof AssetGroup && $feature->getWhenEnabledAction() === '') {
            return 'No register/enqueue action configured for this asset group.';
        }
        if ($feature instanceof Asset && !$feature->willBeRegistered() && !$feature->willBeEnqueued()) {
            foreach (self::discover('assetGroups') as $group) {
                if (in_array($feature, $group->getAssets(), true)
                    && (!$group->isEnabled() || $group->getWhenEnabledAction() === '')) {
                    return 'Asset belongs to a disabled or inactive asset group.';
                }
            }
        }
        return null;
    }

    /**
     * Dispatch a discovered feature to its category's native assertions.
     *
     * @param string $type Feature category.
     * @param FeatureDefinition $feature Selected feature.
     * @return void
     */
    public static function assertFeature(string $type, FeatureDefinition $feature): void
    {
        match ($type) {
            'settings' => self::assertSetting($feature),
            'settingsContainers' => self::assertSettingsContainer($feature),
            'settingsSections' => self::assertSettingsSection($feature),
            'settingsFields' => self::assertSettingField($feature),
            'postTypes' => self::assertPostType($feature),
            'taxonomies' => self::assertTaxonomy($feature),
            'postMeta' => self::assertPostMeta($feature),
            'postMetaContainers' => self::assertPostMetaContainer($feature),
            'assets' => self::assertAsset($feature),
            'assetGroups' => self::assertAssetGroup($feature),
            'blocks' => self::assertBlock($feature),
            'adminPages' => self::assertAdminPage($feature),
            'roles' => self::assertRole($feature),
            'capabilities' => self::assertCapability($feature),
            'tables' => self::assertTable($feature),
            'integrations' => self::assertIntegration($feature),
            'routes' => ResourceChecks::assertRoute($feature),
            'livewire' => ResourceChecks::assertLivewire($feature),
            'views' => ResourceChecks::assertView($feature),
            default => throw new InvalidArgumentException("Unknown feature category '{$type}'."),
        };
    }

    /**
     * Verify post type registration, normalised arguments, supports and taxonomies.
     *
     * @param PostType $postType Instantiated post type.
     * @return void
     */
    public static function assertPostType(PostType $postType): void
    {
        $handle = $postType->getHandle();
        $registered = get_post_type_object($handle);
        Assert::assertInstanceOf(\WP_Post_Type::class, $registered, "Post type '{$handle}' was not registered during init.");
        if ($postType->isCore()) {
            return;
        }
        $args = array_merge($postType->getArgs(), ['description' => $postType->getDescription()]);
        $expected = new \WP_Post_Type($handle, $args);
        foreach ($args as $key => $value) {
            if ($key === 'supports') {
                if ($value === false) {
                    Assert::assertTrue(get_all_post_type_supports($handle) === [], 'Post type unexpectedly supports features.');
                } else {
                    $supports = $value ? (array) $value : ['title', 'editor', 'autosave'];
                    foreach ($supports as $feature => $options) {
                        $support = is_int($feature) ? $options : $feature;
                        Assert::assertTrue(post_type_supports($handle, $support), "Post type support '{$support}' is missing.");
                        if (!is_int($feature) && is_array($options)) {
                            Assert::assertTrue((get_all_post_type_supports($handle)[$support] ?? null) === [$options], "Post type support '{$support}' options do not match.");
                        }
                    }
                }
                continue;
            }
            if ($key === 'taxonomies') {
                foreach ($value as $taxonomy) {
                    Assert::assertTrue(is_object_in_taxonomy($handle, $taxonomy), "Taxonomy '{$taxonomy}' is not attached.");
                }
                continue;
            }
            $property = $key === 'capabilities' ? 'cap' : $key;
            Assert::assertTrue(property_exists($registered, $property) && property_exists($expected, $property), "Post type argument '{$key}' has no registered property.");
            $actualValue = $registered->{$property};
            $expectedValue = $expected->{$property};
            Assert::assertTrue(
                (is_object($actualValue) ? get_object_vars($actualValue) : $actualValue)
                    === (is_object($expectedValue) ? get_object_vars($expectedValue) : $expectedValue),
                "Post type argument '{$key}' does not match its definition."
            );
        }
    }

    /**
     * Verify integration identity, singleton resolution and environment declarations.
     * Readiness and external service connectivity are intentionally separate.
     *
     * @param Integration $integration Instantiated integration.
     * @return void
     */
    public static function assertIntegration(Integration $integration): void
    {
        $register = app(Integrations::class);
        Assert::assertTrue($register->connect($integration->getIdentifier()) === $integration, 'Integration identifier does not resolve to its registered instance.');
        Assert::assertTrue(app($integration::class) === $integration, 'Integration class does not resolve to its registered singleton.');
        Assert::assertNotEmpty($integration->getEnvironments(), 'Integration must declare at least one environment.');
        foreach ($integration->getEnvironments() as $handle => $label) {
            Assert::assertTrue(is_string($handle) && $handle !== '' && is_string($label) && $label !== '', 'Integration environments must have non-empty string handles and labels.');
        }
    }
}
