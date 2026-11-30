<?php

namespace MM\Meros\Tests\Integration;

use InvalidArgumentException;
use MM\Meros\Contracts\Features\Admin\Setting;
use MM\Meros\Contracts\Features\Admin\Page;
use MM\Meros\Contracts\Features\Admin\SettingsSection;
use MM\Meros\Contracts\Features\Assets\Asset;
use MM\Meros\Contracts\Features\Assets\AssetGroup;
use MM\Meros\Contracts\Features\Components\Block;
use MM\Meros\Contracts\Features\Components\DynamicBlock;
use MM\Meros\Contracts\Features\Content\PostType;
use MM\Meros\Contracts\Features\Content\Taxonomy;
use MM\Meros\Contracts\Features\Data\PostMeta;
use MM\Meros\Contracts\Features\Data\PostMetaContainer;
use MM\Meros\Contracts\Features\Integrations\Integration;
use MM\Meros\Contracts\Features\Security\Capability;
use MM\Meros\Contracts\Features\Security\Role;
use MM\Meros\Contracts\Providers\FeatureProvider;
use MM\Meros\Facades\Framework;
use MM\Meros\Facades\Theme;
use MM\Meros\Registers\Admin\SettingsContainers;
use MM\Meros\Registers\Assets\AssetGroups;
use MM\Meros\Registers\Components\Blocks;
use MM\Meros\Registers\Components\DynamicBlocks;
use MM\Meros\Registers\Data\PostMetaContainers;
use MM\Meros\Registers\Data\Tables;
use MM\Meros\Registers\Integrations;
use MM\Meros\Testing\FeatureChecks;
use MM\Meros\Testing\ProjectFeatureTest;
use MM\Meros\Testing\WordPressTestCase;
use PHPUnit\Framework\AssertionFailedError;

/**
 * Tests reusable checks against real native registrations, including broken and ambiguous definitions.
 */
final class FeatureChecksTest extends WordPressTestCase
{
    /**
     * Detect a missing native registration rather than accepting a framework-only setting.
     *
     * @return void
     */
    public function test_setting_checks_require_native_registration_and_matching_group(): void
    {
        $setting = $this->setting(Theme::get(), 'shipping', 'contact');
        $container = $setting->getContainer();
        try {
            FeatureChecks::assertSetting($setting);
            $this->fail('An unregistered WordPress option must fail.');
        } catch (AssertionFailedError $error) {
            $this->assertStringContainsString('was not registered', $error->getMessage());
        }
        $container->registerContainer();
        try {
            FeatureChecks::assertSetting($setting);
            $GLOBALS['wp_registered_settings']['shipping']['group'] = 'wrong_group';
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage('Option group does not match');
            FeatureChecks::assertSetting($setting);
        } finally {
            $container->unregisterContainer();
        }
    }

    /**
     * Scope settings by ownership and reject missing or ambiguous names.
     *
     * @return void
     */
    public function test_settings_can_be_scoped_and_selected_by_qualified_name(): void
    {
        $themeSetting = $this->setting(Theme::get(), 'shipping_theme', 'contact');
        $this->setting(Framework::get(), 'shipping_framework', 'contact');
        $features = FeatureChecks::discover('settings');
        $this->assertSame([$themeSetting], array_values(FeatureChecks::select($features, 'shipping_theme.contact')));
        $this->assertSame([$themeSetting], array_values(FeatureChecks::select(FeatureChecks::discover('settings', 'theme'), 'contact')));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is ambiguous');
        FeatureChecks::select($features, 'contact');
    }

    /**
     * Empty categories and unknown providers are failures, not vacuous passes.
     *
     * @return void
     */
    public function test_empty_scope_and_unknown_provider_fail_explicitly(): void
    {
        try {
            FeatureChecks::select([]);
            $this->fail('An empty feature set must not pass.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('No matching features', $error->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown provider');
        FeatureChecks::discover('postTypes', 'missing_package');
    }

    /**
     * Detect changed native post type properties after successful registration.
     *
     * @return void
     */
    public function test_post_type_checks_detect_mismatched_native_arguments(): void
    {
        $postType = PostType::__make(Theme::get(), function (PostType $type): void {
            $type->handle('shipping-post');
            $type->public();
            $type->label('Shipping Post', 'Shipping Posts');
        });
        $postType->register();
        try {
            FeatureChecks::assertPostType($postType);
            get_post_type_object('shipping-post')->public = false;
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage("argument 'public' does not match");
            FeatureChecks::assertPostType($postType);
        } finally {
            unregister_post_type('shipping-post');
        }
    }

    /**
     * Resolve a registered integration and detect a broken class singleton binding.
     *
     * @return void
     */
    public function test_integration_checks_detect_broken_singleton_resolution(): void
    {
        $integration = app(Integrations::class)->checkout(Theme::get())->makeFrom(ShippingIntegration::class);
        FeatureChecks::assertIntegration($integration);
        $this->assertSame([$integration], array_values(FeatureChecks::select(FeatureChecks::discover('integrations'), 'shipping_integration')));
        $this->app->instance(ShippingIntegration::class, new \stdClass());
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('registered singleton');
        FeatureChecks::assertIntegration($integration);
    }

    /**
     * Treat an empty supports list as WordPress defaults, not as disabled supports.
     *
     * @return void
     */
    public function test_post_type_checks_validate_wordpress_default_supports(): void
    {
        $postType = PostType::__make(Theme::get(), function (PostType $type): void {
            $type->handle('shipping-defaults');
            $type->supports([]);
        });
        $postType->register();
        try {
            FeatureChecks::assertPostType($postType);
            remove_post_type_support('shipping-defaults', 'editor');
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage("support 'editor' is missing");
            FeatureChecks::assertPostType($postType);
        } finally {
            unregister_post_type('shipping-defaults');
        }
    }

    /**
     * Check items and both native subtype registrations, detecting a missing subtype.
     *
     * @return void
     */
    public function test_post_meta_checks_require_registration_on_every_post_type(): void
    {
        $container = app(PostMetaContainers::class)->checkout(Theme::get())->make([
            'name' => 'shipping_meta', 'post_types' => ['post', 'page'], 'show_in_rest' => true,
        ]);
        $item = $container->add('integer', ['name' => 'weight', 'default' => 10]);
        $container->registerContainer();
        try {
            FeatureChecks::assertPostMeta($item);
            FeatureChecks::assertPostMetaContainer($container);
            unregister_post_meta('page', $container->getIdentifier());
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage("was not registered for 'page'");
            FeatureChecks::assertPostMeta($item);
        } finally {
            $container->unregisterContainer();
        }
    }

    /**
     * Discover container-owned items even though the item register is private.
     *
     * @return void
     */
    public function test_post_meta_names_can_be_qualified_and_provider_scoped(): void
    {
        $theme = app(PostMetaContainers::class)->checkout(Theme::get())->make(['name' => 'theme_meta', 'post_types' => ['post']]);
        $framework = app(PostMetaContainers::class)->checkout(Framework::get())->make(['name' => 'framework_meta', 'post_types' => ['post']]);
        $item = $theme->add('string', ['name' => 'code', 'default' => '']);
        $framework->add('string', ['name' => 'code', 'default' => '']);
        $features = FeatureChecks::discover('postMeta');
        $this->assertSame([$item], array_values(FeatureChecks::select($features, 'theme_meta.code')));
        $this->assertSame([$item], array_values(FeatureChecks::select(FeatureChecks::discover('postMeta', 'theme'), 'code')));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is ambiguous');
        FeatureChecks::select($features, 'code');
    }

    /**
     * Detect a broken taxonomy association after native registration succeeded.
     *
     * @return void
     */
    public function test_taxonomy_checks_require_native_post_type_associations(): void
    {
        $taxonomy = Taxonomy::__make(Theme::get(), ['handle' => 'shipping-zone', 'post_types' => ['post']]);
        $taxonomy->register();
        try {
            FeatureChecks::assertTaxonomy($taxonomy);
            unregister_taxonomy_for_object_type('shipping-zone', 'post');
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage('is not attached');
            FeatureChecks::assertTaxonomy($taxonomy);
        } finally {
            unregister_taxonomy('shipping-zone');
        }
    }

    /**
     * Check enqueue-only assets and detect unresolved dependency handles.
     *
     * @return void
     */
    public function test_asset_checks_validate_native_registration_enqueue_and_dependencies(): void
    {
        $asset = Asset::__make(Theme::get(), [
            'handle' => 'shipping-script', 'type' => 'script', 'src' => 'https://example.test/shipping.js',
            'version' => '1', 'in_footer' => true,
        ]);
        $asset->enqueue();
        do_action('wp_enqueue_scripts');
        try {
            FeatureChecks::assertAsset($asset);
            wp_scripts()->registered['shipping-script']->deps = ['missing-shipping-dependency'];
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage("argument 'deps' does not match");
            FeatureChecks::assertAsset($asset);
        } finally {
            wp_dequeue_script('shipping-script');
            wp_deregister_script('shipping-script');
        }
    }

    /**
     * Reject genuinely missing native dependencies, not just changed configuration.
     *
     * @return void
     */
    public function test_asset_checks_reject_declared_but_unregistered_dependencies(): void
    {
        $asset = Asset::__make(Theme::get(), [
            'handle' => 'shipping-style', 'type' => 'style', 'src' => 'https://example.test/shipping.css',
            'dependencies' => ['missing-shipping-style'],
        ]);
        $asset->__registerAsset();
        try {
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage("dependency 'missing-shipping-style' is not registered");
            FeatureChecks::assertAsset($asset);
        } finally {
            wp_deregister_style('shipping-style');
        }
    }

    /**
     * Disambiguate handles shared between separate asset areas.
     *
     * @return void
     */
    public function test_asset_selection_preserves_area_distinctions(): void
    {
        $site = Asset::__make(Theme::get(), [
            'handle' => 'shipping-shared', 'type' => 'script', 'area' => 'site', 'src' => '/site.js',
        ]);
        $admin = Asset::__make(Theme::get(), [
            'handle' => 'shipping-shared', 'type' => 'script', 'area' => 'admin', 'src' => '/admin.js',
        ]);
        $features = ['theme/shipping-shared@site' => $site, 'theme/shipping-shared@admin' => $admin];
        $this->assertSame([$site], array_values(FeatureChecks::select($features, 'shipping-shared@site')));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is ambiguous');
        FeatureChecks::select($features, 'shipping-shared');
    }

    /**
     * Preserve switch defaults and never treat disabled members as native passes.
     *
     * @return void
     */
    public function test_disabled_blocks_and_asset_groups_have_explicit_skip_reasons(): void
    {
        $block = app(Blocks::class)->checkout(Theme::get())->makeFrom(DisabledShippingBlock::class);
        $group = app(AssetGroups::class)->checkout(Theme::get())->makeFrom(DisabledShippingAssets::class);
        do_action('meros_framework_booted', Framework::get());
        $this->assertFalse($block->isEnabled());
        $this->assertFalse($group->isEnabled());
        $this->assertStringContainsString('Disabled', FeatureChecks::skipReason($block));
        $this->assertStringContainsString('Disabled', FeatureChecks::skipReason($group));
        $this->assertStringContainsString('disabled or inactive', FeatureChecks::skipReason($group->getAssets()[0]));
        $this->assertFalse(\WP_Block_Type_Registry::get_instance()->is_registered($block->getName()));
        $this->assertFalse($group->getAssets()[0]->willBeEnqueued());
    }

    /**
     * Verify the published reporting path cannot turn an all-skipped selection into a pass.
     *
     * @return void
     */
    public function test_all_disabled_features_are_reported_as_skipped_and_fail_the_gate(): void
    {
        $block = app(Blocks::class)->checkout(Theme::get())->makeFrom(DisabledShippingBlock::class);
        do_action('meros_framework_booted', Framework::get());
        set_current_screen('dashboard');
        foreach (['_maybe_update_core', '_maybe_update_plugins', '_maybe_update_themes', 'wp_admin_headers', 'send_frame_options_header'] as $callback) {
            remove_action('admin_init', $callback);
        }
        $variables = [
            'MEROS_TEST_FEATURE_TYPE' => 'blocks',
            'MEROS_TEST_FEATURE_PROVIDER' => 'theme',
            'MEROS_TEST_FEATURE_NAME' => $block->getName(),
        ];
        $previous = [];
        foreach ($variables as $key => $value) {
            $previous[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        ob_start();
        try {
            try {
                (new ProjectFeatureTest('test_project_features'))->test_project_features();
                $this->fail('An all-skipped selection must not pass.');
            } catch (AssertionFailedError $error) {
                $this->assertStringContainsString('All selected features were skipped', $error->getMessage());
            }
        } finally {
            $output = ob_get_clean();
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
        $this->assertStringContainsString('[SKIP] blocks', $output);
        $this->assertStringContainsString('0 feature(s) checked, 0 failed, 1 skipped.', $output);
        $this->assertStringNotContainsString('[PASS]', $output);
    }

    /**
     * Check enabled group membership and reject a missing native member.
     *
     * @return void
     */
    public function test_enabled_asset_group_checks_validate_each_native_member(): void
    {
        $asset = Asset::__make(Theme::get(), [
            'handle' => 'shipping-group-script', 'type' => 'script', 'src' => '/shipping-group.js',
        ]);
        $group = AssetGroup::__make(Theme::get(), function (AssetGroup $group) use ($asset): void {
            $group->name('shipping_group')->add($asset)->enqueue();
        });
        do_action('meros_framework_booted', Framework::get());
        do_action('wp_enqueue_scripts');
        try {
            $this->assertNull(FeatureChecks::skipReason($group));
            FeatureChecks::assertAssetGroup($group);
            wp_deregister_script('shipping-group-script');
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage("Asset 'shipping-group-script' was not registered");
            FeatureChecks::assertAssetGroup($group);
        } finally {
            wp_dequeue_script('shipping-group-script');
            wp_deregister_script('shipping-group-script');
        }
    }

    /**
     * Detect a missing physical table even when a creation record remains.
     *
     * @return void
     */
    public function test_table_checks_require_the_physical_table_and_migration_record(): void
    {
        $table = app(Tables::class)->checkout(Framework::get())->get('meros_external_connections');
        FeatureChecks::assertTable($table);
        $this->app['db']->connection()->getSchemaBuilder()->drop('meros_external_connections');
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage("Physical table 'meros_external_connections' is missing");
        FeatureChecks::assertTable($table);
    }

    /**
     * Discover both block registers and detect a corrupted dynamic attribute schema.
     *
     * @return void
     */
    public function test_dynamic_block_checks_validate_attributes_and_native_rendering(): void
    {
        $block = app(DynamicBlocks::class)->checkout(Theme::get())->make(function (DynamicBlock $block): void {
            $block->name('shipping-card');
            $block->title('Shipping Card');
            $block->attribute('weight', ['type' => 'integer', 'default' => 10]);
            $block->renderCallback(fn () => 'Shipping');
        });
        do_action('meros_framework_booted', Framework::get());
        do_action('init');
        set_current_screen('dashboard');
        foreach (['_maybe_update_core', '_maybe_update_plugins', '_maybe_update_themes', 'wp_admin_headers', 'send_frame_options_header'] as $callback) {
            remove_action('admin_init', $callback);
        }
        do_action('admin_init');
        try {
            $this->assertContains($block, FeatureChecks::discover('blocks', 'theme'));
            FeatureChecks::assertBlock($block);
            \WP_Block_Type_Registry::get_instance()->get_registered($block->getName())->attributes['weight']['type'] = 'string';
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage("attribute 'weight' does not match");
            FeatureChecks::assertBlock($block);
        } finally {
            unregister_block_type($block->getName());
        }
    }

    /**
     * Use block.json's native name and metadata rather than unused PHP arguments.
     *
     * @return void
     */
    public function test_static_block_checks_use_native_metadata(): void
    {
        $this->files->ensureDirectoryExists($this->directory . '/shipping-block');
        $this->files->put($this->directory . '/shipping-block/block.json', json_encode([
            'apiVersion' => 3, 'name' => 'shipping/static-card', 'title' => 'Shipping Static',
            'attributes' => ['code' => ['type' => 'string', 'default' => '']],
        ], JSON_THROW_ON_ERROR));
        $block = app(Blocks::class)->checkout(Theme::get())->make(function (Block $block): void {
            $block->name('shipping-static');
            $block->path($this->directory . '/shipping-block');
        });
        do_action('meros_framework_booted', Framework::get());
        do_action('init');
        try {
            $this->assertSame([$block], array_values(FeatureChecks::select(FeatureChecks::discover('blocks', 'theme'), 'shipping/static-card')));
            FeatureChecks::assertBlock($block);
            \WP_Block_Type_Registry::get_instance()->get_registered('shipping/static-card')->title = 'Wrong';
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage("argument 'title' does not match");
            FeatureChecks::assertBlock($block);
        } finally {
            unregister_block_type('shipping/static-card');
        }
    }

    /**
     * Validate section and settings-field hooks, detecting a missing native field.
     *
     * @return void
     */
    public function test_settings_ui_checks_require_native_section_and_field(): void
    {
        $section = SettingsSection::__make(Theme::get(), [
            'id' => 'shipping-section', 'title' => 'Shipping', 'menu_page' => 'shipping-page',
        ]);
        $section->register();
        FeatureChecks::assertSettingsSection($section);
        $setting = $this->setting(Theme::get(), 'shipping_ui', 'contact');
        $setting->field();
        $field = $setting->getSettingsField();
        $field->page('shipping-page')->section('shipping-section')->register();
        try {
            FeatureChecks::assertSettingField($setting);
            $this->assertContains($setting, FeatureChecks::discover('settingsFields', 'theme'));
            unset($GLOBALS['wp_settings_fields']['shipping-page']['shipping-section']);
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage('not registered in its declared page and section');
            FeatureChecks::assertSettingField($setting);
        } finally {
            unset($GLOBALS['wp_settings_sections']['shipping-page'], $GLOBALS['wp_settings_fields']['shipping-page']);
        }
    }

    /**
     * Detect an incorrect native admin page capability without rendering the page.
     *
     * @return void
     */
    public function test_admin_page_checks_validate_native_menu_and_callback(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $page = Page::__make(Theme::get(), ['slug' => 'shipping-admin', 'title' => 'Shipping', 'menu_title' => 'Shipping']);
        $page->register();
        try {
            FeatureChecks::assertAdminPage($page);
            foreach ($GLOBALS['menu'] as &$item) {
                if ($item[2] === 'shipping-admin') {
                    $item[1] = 'wrong_capability';
                }
            }
            unset($item);
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage('capability does not match');
            FeatureChecks::assertAdminPage($page);
        } finally {
            remove_menu_page('shipping-admin');
        }
    }

    /**
     * Detect a missing custom role grant after successful native registration.
     *
     * @return void
     */
    public function test_role_checks_validate_declared_grants(): void
    {
        $role = Role::__make(Theme::get(), ['handle' => 'shipping_manager', 'capabilities' => ['read' => true, 'delete_posts' => false]]);
        $role->register();
        try {
            FeatureChecks::assertRole($role);
            get_role('shipping_manager')->remove_cap('read');
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage("Role capability 'read'");
            FeatureChecks::assertRole($role);
        } finally {
            remove_role('shipping_manager');
        }
    }

    /**
     * Detect a missing declared capability grant on a non-administrator role.
     *
     * @return void
     */
    public function test_capability_checks_require_all_declared_role_grants(): void
    {
        $capability = Capability::__make(Theme::get(), ['name' => 'manage_shipping', 'roles' => ['editor']]);
        $capability->register();
        try {
            FeatureChecks::assertCapability($capability);
            get_role('editor')->remove_cap('manage_shipping');
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage("grant is incorrect for 'editor'");
            FeatureChecks::assertCapability($capability);
        } finally {
            get_role('administrator')->remove_cap('manage_shipping');
            get_role('editor')->remove_cap('manage_shipping');
        }
    }

    /**
     * Add a fieldless setting through the public container API.
     *
     * @param FeatureProvider $provider Feature owner.
     * @param string $containerName Native option name.
     * @param string $name Setting name.
     * @return Setting
     */
    private function setting(FeatureProvider $provider, string $containerName, string $name): Setting
    {
        $container = app(SettingsContainers::class)->checkout($provider)->make(['name' => $containerName]);
        return $container->add('string', function (Setting $setting) use ($name): void {
            $setting->name($name);
            $setting->default('hello');
        });
    }
}

class ShippingIntegration extends Integration
{
}

class DisabledShippingBlock extends Block
{
    /**
     * Define a block that intentionally defaults to disabled.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->name('disabled-shipping');
        $this->switch('Disabled shipping', default: false);
    }
}

class DisabledShippingAssets extends AssetGroup
{
    /**
     * Define a group whose asset must remain inactive with its default switch.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->name('disabled_shipping_assets');
        $this->switch('Disabled shipping assets', default: false);
        $this->add(Asset::__make($this->getProvider(), [
            'handle' => 'disabled-shipping-script', 'type' => 'script', 'src' => '/disabled.js',
        ]));
        $this->enqueue();
    }
}
