<?php

namespace MM\Meros\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Config\Repository;
use Illuminate\Support\Facades\Facade;
use MM\Meros\App\Components\Fields\Checkbox;
use MM\Meros\App\Components\Fields\Select;
use MM\Meros\App\Components\Fields\TextArea;
use MM\Meros\Contracts\Features\Admin\SettingsContainer;
use MM\Meros\Contracts\Features\Admin\Setting;
use MM\Meros\Contracts\Features\Admin\SettingsField;
use MM\Meros\Contracts\Features\Data\DataContainer;
use MM\Meros\Contracts\Features\Data\DataItem;
use MM\Meros\Contracts\Features\Integrations\Integration;
use MM\Meros\Contracts\Features\Components\Field;
use MM\Meros\Contracts\Providers\FeatureProvider;
use MM\Meros\Contracts\Registers\Maker;
use MM\Meros\Registers\Admin\SettingsContainers as SettingsContainersRegister;
use MM\Meros\Tests\Support\LabelTestIntegration;
use MM\Meros\Tests\Support\LabelTestSetting;
use MM\Meros\Tests\Support\CrmCategoryTestIntegration;
use MM\Meros\Tests\Support\ExternalRecordsTestIntegration;
use MM\Meros\Tests\Support\MailCategoryTestIntegration;
use MM\Meros\Tests\Support\ShorthandTestSetting;
use MM\Meros\Tests\Support\ConfigureSettingsTestIntegration;
use MM\Meros\Tests\Support\OrderedSettingsTestIntegration;
use MM\Meros\Tests\Support\RequiredRenderField;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Tests environment-specific integration setting keys and labels for single and multiple environments.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class IntegrationSettingLabelsTest extends TestCase {
    protected function setUp(): void {
        require_once dirname(__DIR__) . '/Support/IntegrationSettingLabels.php';
        $container = new Container();
        $container->instance('config', new Repository());
        Container::setInstance($container);
    }

    private function applyIntegrationSetting(array $environments, string $current): array {
        $provider = new class implements FeatureProvider {
            public function get(): static { return $this; }
            public function getHandle(bool $slug = false): string { return 'tests'; }
            public function getName(): string { return 'Tests'; }
            public function getPath(string $subPath = ''): string { return $subPath; }
            public function getUri(string $subPath = ''): string { return $subPath; }
            public function getPreference(string $key, bool $fullPath = true): mixed { return null; }
            public function resolveSettingsContainer(SettingsContainersRegister $register): SettingsContainer {
                throw new \LogicException('Not used in this test.');
            }
        };
        $container = (new ReflectionClass(SettingsContainer::class))->newInstanceWithoutConstructor();
        $integration = (new ReflectionClass(LabelTestIntegration::class))->newInstanceWithoutConstructor();
        $integration->initialiseForTest($environments, $current);
        $integration->setProvider($provider);

        $register = new class($container) {
            public function __construct(private SettingsContainer $container) {}
            public function checkout(FeatureProvider $provider): static { return $this; }
            public function get(string $name): SettingsContainer { return $this->container; }
        };
        Facade::setFacadeApplication(new Container());
        Facade::clearResolvedInstances();
        Facade::getFacadeApplication()->instance('meros.registers.settings_containers', $register);
        (new ReflectionMethod(Integration::class, 'resolveSettingsContainer'))->invoke($integration);
        (new ReflectionMethod(Integration::class, 'initConfigurationValues'))->invoke($integration);

        $setting = (new ReflectionClass(LabelTestSetting::class))->newInstanceWithoutConstructor();
        $setting->initialiseForTest('client_id', 'Client ID');
        $callback = (new ReflectionProperty(DataContainer::class, 'onAddCallback'))->getValue($container);
        $callback($setting, $container);
        return [$setting, $container->getItems(), $integration, $container];
    }

    public function testSingleEnvironmentKeepsSuffixedKeyWithoutLabelSuffix(): void {
        foreach (['default' => 'Default', 'production' => 'Production'] as $name => $label) {
            [$setting, $others] = $this->applyIntegrationSetting([$name => $label], $name);
            self::assertSame('client_id_' . $name, $setting->getName());
            self::assertSame('Client ID', $setting->getLabel());
            self::assertSame([], $others);
        }
    }

    public function testMultipleEnvironmentsUseActiveAndInactiveLabels(): void {
        foreach (['sandbox' => 'production', 'production' => 'sandbox'] as $active => $inactive) {
            [$setting, $others, $integration] = $this->applyIntegrationSetting(
                ['sandbox' => 'Sandbox', 'production' => 'Production'],
                $active
            );
            self::assertSame('client_id_' . $active, $setting->getName());
            self::assertSame('Client ID (' . ucfirst($active) . ')', $setting->getLabel());
            self::assertCount(1, $others);
            self::assertSame('client_id_' . $inactive, $others[0]->getName());
            self::assertSame('Client ID (' . ucfirst($inactive) . ')', $others[0]->getLabel());
            $environment = new ReflectionMethod(Integration::class, 'settingEnvironment');
            self::assertSame($active, $environment->invoke($integration, 'client_id_' . $active));
            self::assertSame($inactive, $environment->invoke($integration, 'client_id_' . $inactive));
        }
    }

    public function testHiddenRequiredFieldDoesNotBlockTheSettingsForm(): void {
        $setting = (new ReflectionClass(LabelTestSetting::class))->newInstanceWithoutConstructor();
        $setting->initialiseForTest('client_id_production', 'Client ID');
        $container = (new ReflectionClass(SettingsContainer::class))->newInstanceWithoutConstructor();
        $container->setConfigurationValue('client_id_production', '');
        (new ReflectionProperty(DataItem::class, 'container'))->setValue($setting, $container);
        $field = (new ReflectionClass(RequiredRenderField::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Field::class, 'dataType'))->setValue($field, 'string');
        $field->required();
        $settingsField = SettingsField::make($setting);
        $settingsField->field($field);
        $settingsField->hide();

        ob_start();
        $settingsField->render();
        self::assertSame('optional', ob_get_clean());
        self::assertTrue($field->isRequired());
        $settingsField->hide(false);
        ob_start();
        $settingsField->render();
        self::assertSame('required', ob_get_clean());
    }

    public function testConfiguredSettingsUseDefaultsAndRespectPerEnvironmentReadOnlyConfiguration(): void {
        config([
            'integrations.label_test' => [
                'allow_configuration' => true,
                'client_id' => 'global-client',
                'environments' => [
                    'production' => [
                        'allow_configuration' => false,
                        'client_id' => 'production-client',
                    ],
                    'sandbox' => [
                        'allow_configuration' => true,
                        'client_id' => 'sandbox-client',
                    ],
                ],
            ],
        ]);

        [$setting, , $integration, $container] = $this->applyIntegrationSetting(
            ['sandbox' => 'Sandbox', 'production' => 'Production'],
            'production'
        );
        (new ReflectionProperty(DataContainer::class, 'cachedValue'))
            ->setValue($container, ['client_id_production' => 'saved-client']);
        $field = (new ReflectionClass(TextArea::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Field::class, 'dataType'))->setValue($field, 'string');
        (new ReflectionProperty(DataItem::class, 'field'))->setValue($setting, $field);

        (new ReflectionMethod(Integration::class, 'configureSettingFromConfig'))
            ->invoke($integration, $setting, 'client_id', 'production');

        self::assertSame('production-client', $setting->getDefault());
        self::assertTrue($field->isReadonly());
        self::assertSame('production-client', $container->getItemValue('client_id_production', true));

        $sandboxSetting = (new ReflectionClass(LabelTestSetting::class))->newInstanceWithoutConstructor();
        $sandboxSetting->initialiseForTest('client_id_sandbox', 'Client ID');
        $sandboxField = (new ReflectionClass(TextArea::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Field::class, 'dataType'))->setValue($sandboxField, 'string');
        (new ReflectionProperty(DataItem::class, 'field'))->setValue($sandboxSetting, $sandboxField);

        (new ReflectionMethod(Integration::class, 'configureSettingFromConfig'))
            ->invoke($integration, $sandboxSetting, 'client_id', 'sandbox');

        self::assertSame('sandbox-client', $sandboxSetting->getDefault());
        self::assertFalse($sandboxField->isReadonly());
    }

    public function testLockedValuesAreAvailableBeforeTheirSettingsAreAdded(): void {
        config(['integrations.label_test' => [
            'allow_configuration' => false,
            'client_id' => 'global-client',
            'custom_setting' => null,
            'environments' => [
                'production' => ['client_id' => 'production-client'],
                'sandbox' => ['allow_configuration' => true],
            ],
        ]]);
        [, , , $container] = $this->applyIntegrationSetting(
            ['sandbox' => 'Sandbox', 'production' => 'Production'],
            'production'
        );
        (new ReflectionProperty(DataContainer::class, 'cachedValue'))->setValue($container, [
            'custom_setting_production' => 'saved-value',
            'client_id_sandbox' => 'saved-sandbox',
        ]);

        self::assertSame('production-client', $container->getItemValue('client_id_production'));
        self::assertNull($container->getItemValue('custom_setting_production'));
        self::assertSame('saved-sandbox', $container->getItemValue('client_id_sandbox'));
    }

    public function testCategoriesFollowIntegrationInterfaces(): void {
        $crm = (new ReflectionClass(CrmCategoryTestIntegration::class))->newInstanceWithoutConstructor();
        $mail = (new ReflectionClass(MailCategoryTestIntegration::class))->newInstanceWithoutConstructor();
        $general = (new ReflectionClass(LabelTestIntegration::class))->newInstanceWithoutConstructor();

        self::assertSame('crm', $crm->getCategory());
        self::assertSame('mail', $mail->getCategory());
        self::assertSame('general', $general->getCategory());
    }

    public function testSettingShorthandsRegisterFieldsAndEncryptOnlyKeys(): void {
        [, , $integration, $container] = $this->applyIntegrationSetting(['default' => 'Default'], 'default');
        (new ReflectionProperty(DataContainer::class, 'name'))->setValue($container, 'test_settings');
        (new ReflectionProperty(DataContainer::class, 'itemClass'))->setValue($container, Setting::class);
        (new ReflectionProperty(DataContainer::class, 'onAddCallback'))->setValue($container, null);
        $container->setProvider($integration->getProvider());

        $register = $this->createMock(Maker::class);
        $register->method('checkout')->willReturnSelf();
        $register->method('make')->willReturnCallback(function ($callback) {
            $setting = (new ReflectionClass(ShorthandTestSetting::class))->newInstanceWithoutConstructor();
            $setting->initialiseForTest('placeholder', '');
            (new ReflectionProperty(DataItem::class, 'dataType'))->setValue($setting, 'string');
            $callback($setting);
            return $setting;
        });
        Facade::getFacadeApplication()->instance('meros.helpers.registers', new class($register) {
            public function __construct(private Maker $register) {}
            public function getRegisterFor(string $class): Maker { return $this->register; }
        });

        (new ReflectionMethod(Integration::class, 'key'))->invoke($integration, 'secret', 'Secret', 'A secret');
        (new ReflectionMethod(Integration::class, 'key'))->invoke($integration, 'public_key', 'Public key', 'A key', false, 'text', ['placeholder' => 'Key']);
        (new ReflectionMethod(Integration::class, 'stringSetting'))->invoke($integration, 'email', 'Email', 'An email', 'email');
        [$secret, $publicKey, $email] = $container->getItems();

        self::assertTrue($secret->isEncrypted());
        self::assertSame('password', $secret->getField()->getType());
        self::assertFalse($publicKey->isEncrypted());
        self::assertSame('text', $publicKey->getField()->getType());
        self::assertSame(['placeholder' => 'Key'], $publicKey->fieldOptions);
        self::assertFalse($email->isEncrypted());
        self::assertSame('email', $email->getField()->getType());
    }

    public function testSettingsAddedInConfigureReceiveEnvironmentConfiguration(): void {
        config(['integrations.label_test' => [
            'allow_configuration' => false,
            'environments' => [
                'production' => ['tenant_id' => 'configured-tenant'],
                'sandbox' => ['allow_configuration' => true],
            ],
        ]]);
        [, , $original, $container] = $this->applyIntegrationSetting(
            ['sandbox' => 'Sandbox', 'production' => 'Production'],
            'production'
        );
        $integration = (new ReflectionClass(ConfigureSettingsTestIntegration::class))->newInstanceWithoutConstructor();
        $integration->initialiseForTest(['sandbox' => 'Sandbox', 'production' => 'Production'], 'production');
        $integration->setProvider($original->getProvider());
        (new ReflectionProperty(Integration::class, 'settings'))->setValue($integration, $container);
        (new ReflectionProperty(DataContainer::class, 'name'))->setValue($container, 'test_settings');
        (new ReflectionProperty(DataContainer::class, 'itemClass'))->setValue($container, Setting::class);
        (new ReflectionProperty(DataContainer::class, 'items'))->setValue($container, []);
        $container->setProvider($integration->getProvider());

        $register = $this->createMock(Maker::class);
        $register->method('checkout')->willReturnSelf();
        $register->method('make')->willReturnCallback(function ($callback) {
            $setting = (new ReflectionClass(ShorthandTestSetting::class))->newInstanceWithoutConstructor();
            $setting->initialiseForTest('placeholder', '');
            (new ReflectionProperty(DataItem::class, 'dataType'))->setValue($setting, 'string');
            $callback($setting);
            return $setting;
        });
        Facade::getFacadeApplication()->instance('meros.helpers.registers', new class($register) {
            public function __construct(private Maker $register) {}
            public function getRegisterFor(string $class): Maker { return $this->register; }
        });

        (new ReflectionMethod(ConfigureSettingsTestIntegration::class, 'configure'))->invoke($integration);
        [$production, $sandbox] = $container->getItems();
        self::assertSame('tenant_id_production', $production->getName());
        self::assertSame('tenant_id_sandbox', $sandbox->getName());
        self::assertTrue($production->getField()->isReadonly());
        self::assertFalse($sandbox->getField()->isReadonly());
        self::assertSame('configured-tenant', $container->getItemValue('tenant_id_production'));
    }

    public function testSettingsOrderChangesRegisteredFieldsForAllEnvironments(): void {
        $integration = (new ReflectionClass(OrderedSettingsTestIntegration::class))->newInstanceWithoutConstructor();
        $integration->initialiseForTest(['sandbox' => 'Sandbox', 'production' => 'Production'], 'production');
        $container = (new ReflectionClass(SettingsContainer::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Integration::class, 'settings'))->setValue($integration, $container);
        $names = [
            'label_test_current_environment',
            'sf_invokable_flows_production', 'sf_invokable_flows_sandbox',
            'extra_production', 'extra_sandbox',
            'queryable_objects_production', 'queryable_objects_sandbox',
            'client_id_production', 'client_id_sandbox',
            'client_secret_production', 'client_secret_sandbox',
            'base_url_production', 'base_url_sandbox',
            'other_production', 'other_sandbox',
        ];
        foreach ($names as $name) {
            $setting = (new ReflectionClass(LabelTestSetting::class))->newInstanceWithoutConstructor();
            $setting->initialiseForTest($name, $name);
            $field = (new ReflectionClass(TextArea::class))->newInstanceWithoutConstructor();
            (new ReflectionProperty(Field::class, 'id'))->setValue($field, $name);
            $field->label($name);
            $settingsField = SettingsField::make($setting)->page('integration-test')->field($field);
            (new ReflectionProperty(Setting::class, 'settingsField'))->setValue($setting, $settingsField);
            $container->__pushItem($setting);
        }

        (new ReflectionMethod(Integration::class, 'applySettingsOrder'))->invoke($integration);
        foreach ($GLOBALS['labelTestHooks']['admin_init'][10] as $callback) {
            $callback();
        }

        self::assertSame([
            'label_test_current_environment',
            'base_url_production', 'base_url_sandbox',
            'client_id_production', 'client_id_sandbox',
            'client_secret_production', 'client_secret_sandbox',
            'sf_invokable_flows_production', 'sf_invokable_flows_sandbox',
            'queryable_objects_production', 'queryable_objects_sandbox',
            'extra_production', 'extra_sandbox', 'other_production', 'other_sandbox',
        ], $GLOBALS['labelTestFields']['integration-test']['default']);
    }

    public function testExternalObjectSettingsRefreshMetadataWhenTheObjectChanges(): void {
        [, , $original, $container] = $this->applyIntegrationSetting(['default' => 'Default'], 'default');
        $integration = (new ReflectionClass(ExternalRecordsTestIntegration::class))->newInstanceWithoutConstructor();
        $integration->initialiseForTest(['default' => 'Default'], 'default');
        $integration->setProvider($original->getProvider());
        (new ReflectionProperty(Integration::class, 'settings'))->setValue($integration, $container);
        (new ReflectionProperty(DataContainer::class, 'name'))->setValue($container, 'test_settings');
        (new ReflectionProperty(DataContainer::class, 'itemClass'))->setValue($container, Setting::class);
        (new ReflectionProperty(DataContainer::class, 'onAddCallback'))->setValue($container, null);
        $container->setProvider($integration->getProvider());

        $register = $this->createMock(Maker::class);
        $register->method('checkout')->willReturnSelf();
        $register->method('make')->willReturnCallback(function ($callback) {
            $setting = (new ReflectionClass(ShorthandTestSetting::class))->newInstanceWithoutConstructor();
            $setting->initialiseForTest('placeholder', '');
            (new ReflectionProperty(DataItem::class, 'dataType'))->setValue($setting, 'array');
            $callback($setting);
            return $setting;
        });
        Facade::getFacadeApplication()->instance('meros.helpers.registers', new class($register) {
            public function __construct(private Maker $register) {}
            public function getRegisterFor(string $class): Maker { return $this->register; }
        });

        (new ReflectionMethod(ExternalRecordsTestIntegration::class, 'configureQueryableObjects'))->invoke($integration);
        $setting = $container->getItems()[0];
        $old = [['object_name' => 'Contact', 'fields_cache' => [['name' => 'old-field']]]];
        $same = $setting->whenUpdated([['object_name' => 'Contact', 'object_nickname' => 'My-Contact']], $old, 'queryable_objects', 'settings');
        self::assertSame('my_contact', $same[0]['object_nickname']);
        self::assertSame([['name' => 'old-field']], $same[0]['fields_cache']);

        $changed = $setting->whenUpdated([['object_name' => 'Account']], $old, 'queryable_objects', 'settings');
        self::assertSame([['name' => 'Account']], $changed[0]['fields_cache']);
        self::assertFalse($changed[0]['object_update_fields']);
    }

    public function testForcedEnabledDisablesSwitchAndPreservesSavedValue(): void {
        config(['integrations.label_test' => ['force_enabled' => true, 'allow_configuration' => true]]);
        [, , $integration, $container] = $this->applyIntegrationSetting(['default' => 'Default'], 'default');
        $setting = (new ReflectionClass(LabelTestSetting::class))->newInstanceWithoutConstructor();
        $setting->initialiseForTest('label_test_enabled', 'Enable integration');
        $field = (new ReflectionClass(Checkbox::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(DataItem::class, 'field'))->setValue($setting, $field);
        (new ReflectionProperty(DataContainer::class, 'cachedValue'))->setValue($container, ['label_test_enabled' => false]);

        (new ReflectionMethod(Integration::class, 'configureEnabledSetting'))
            ->invoke($integration, $setting, $container);
        (new ReflectionProperty(Integration::class, 'merosSettings'))->setValue($integration, $container);
        (new ReflectionProperty(Integration::class, 'enabled'))->setValue($integration, $container->getItemValue('label_test_enabled'));

        self::assertTrue($field->isDisabled());
        self::assertTrue($container->getItemValue('label_test_enabled', true));
        self::assertTrue($integration->isEnabled());
        self::assertTrue($integration->isEnabled(true));
        self::assertFalse($setting->whenUpdated(true, false, 'label_test_enabled', 'settings'));
        self::assertTrue($setting->whenUpdated(false, true, 'label_test_enabled', 'settings'));
    }

    public function testUnforcedEnabledSwitchUsesSavedState(): void {
        foreach ([[], ['force_enabled' => false]] as $configuration) {
            config(['integrations.label_test' => $configuration]);
            [, , $integration, $container] = $this->applyIntegrationSetting(['default' => 'Default'], 'default');
            $setting = (new ReflectionClass(LabelTestSetting::class))->newInstanceWithoutConstructor();
            $setting->initialiseForTest('label_test_enabled', 'Enable integration');
            $field = (new ReflectionClass(Checkbox::class))->newInstanceWithoutConstructor();
            (new ReflectionProperty(DataItem::class, 'field'))->setValue($setting, $field);
            (new ReflectionProperty(DataContainer::class, 'cachedValue'))->setValue($container, ['label_test_enabled' => false]);

            (new ReflectionMethod(Integration::class, 'configureEnabledSetting'))
                ->invoke($integration, $setting, $container);

            self::assertFalse($field->isDisabled());
            self::assertFalse($container->getItemValue('label_test_enabled'));
            self::assertTrue($setting->whenUpdated(true, false, 'label_test_enabled', 'settings'));
        }
    }

    public function testEnvironmentSelectorHonoursSwitchingConfiguration(): void {
        foreach ([
            [['allow_environment_switching' => false], true],
            [['allow_environment_switching' => true], false],
            [[], false],
        ] as [$configuration, $disabled]) {
            config(['integrations.label_test' => $configuration]);
            [, , $integration, $container] = $this->applyIntegrationSetting(
                ['sandbox' => 'Sandbox', 'production' => 'Production'],
                'sandbox'
            );
            $setting = (new ReflectionClass(LabelTestSetting::class))->newInstanceWithoutConstructor();
            $setting->initialiseForTest('label_test_current_environment', 'Current Environment');
            $field = (new ReflectionClass(Select::class))->newInstanceWithoutConstructor();
            (new ReflectionProperty(DataContainer::class, 'cachedValue'))
                ->setValue($container, ['label_test_current_environment' => 'sandbox']);

            (new ReflectionMethod(Integration::class, 'configureEnvironmentSwitch'))
                ->invoke($integration, $setting, $field);

            self::assertSame($disabled, $field->isDisabled());
            self::assertSame('sandbox', $container->getItemValue('label_test_current_environment'));
            self::assertSame(
                $disabled ? 'sandbox' : 'production',
                $setting->whenUpdated('production', 'sandbox', 'label_test_current_environment', 'settings')
            );
        }
    }
}
