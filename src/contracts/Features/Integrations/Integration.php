<?php

namespace MM\Meros\Contracts\Features\Integrations;

use Closure;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;

use MM\Meros\Contracts\Feature;
use MM\Meros\Contracts\Features\Registrable;

use MM\Meros\Contracts\Features\Admin\Page;
use MM\Meros\Contracts\Features\Admin\Setting;
use MM\Meros\Contracts\Features\Admin\SettingsContainer;
use MM\Meros\Contracts\Features\Components\Field;

use MM\Meros\App\Admin\Pages\MerosIntegrations as IntegrationsPage;

use MM\Meros\Contracts\Features\Concerns\IsRegistrable;
use MM\Meros\Contracts\Features\Concerns\MakesItems;
use MM\Meros\Contracts\Features\Concerns\InstantiatesItems;

use MM\Meros\Contracts\Features\Automation\FlowAction;
use MM\Meros\Contracts\Features\Integrations\Interfaces\CRM;
use MM\Meros\Contracts\Features\Integrations\Interfaces\Mailer;

use MM\Meros\Facades\Framework;
use MM\Meros\Facades\Admin\SettingsContainers;

use MM\Meros\Support\HttpClient;
use MM\Meros\Support\ClassInfo;

abstract class Integration extends Feature implements Registrable {
    /**
     * The name of the integration, which is used as its identifier.
     *
     * @var string
     */
    final protected string $name;

    /**
     * The category of the integration.
     *
     * @var string
     */
    protected string $category = 'general';

    /**
     * Instructions to display for the integration.
     *
     * @var string
     */
    protected string $instructions = '';

    /**
     * The integration's available environments.
     *
     * @var array
     */
    protected array $environments = [];

    /**
     * The setting name used to determine the integration's current environment.
     *
     * @var string
     */
    protected string $currentEnvironmentSettingName = '';

    /**
     * The currently enabled environment for the setting.
     *
     * @var string
     */
    protected string $currentEnvironment = '';

    /**
     * The environment override for the integration.
     *
     * @var string|null
     */
    private ?string $environmentOverride = null;

    /**
     * Environment associated with each registered integration setting.
     *
     * @var array<string, string>
     */
    private array $settingEnvironments = [];

    /**
     * Instantiated flow actions for the integration.
     *
     * @var array<FlowAction>
     */
    private array $flowActions = [];

    /**
     * Whether the integration is enabled or not.
     *
     * @var boolean
     */
    private bool $enabled;

    /**
     * The menu page associated with the integration.
     *
     * @var Page
     */
    final protected Page $menuPage;

    /**
     * The settings container which stores this integration's on/off switch.
     * 
     * @var SettingsContainer
     */
    final protected SettingsContainer $merosSettings;

    /**
     * The settings container associated with the integration.
     *
     * @var SettingsContainer
     */
    final protected SettingsContainer $settings;

    /**
     * An instance of HttpClient for use when needed.
     * 
     * @var HttpClient
     */
    final protected HttpClient $httpClient;

    private array $lastError = [];

    use IsRegistrable, MakesItems, InstantiatesItems;

    // =========================================================================
    // Initialisation
    // =========================================================================

    protected function init(): void {
        $this->identifier('name', 'snake');
        $provider = $this->getProvider();
        $providerHandle = $provider->getHandle();

        $this->environments = $this->environments();

        $this->name($providerHandle . class_basename(static::class));
        $this->currentEnvironmentSettingName = $this->getName() . '_current_environment';

        $this->resolveMenuPage();
        $this->resolveSettingsContainer();
        $this->initConfigurationValues();
        $this->initSettings();
        $this->initEnvironmentSwitch();

        $this->httpClient = new HttpClient();

        if (method_exists($this, 'initOAuth')) {
            $this->initOAuth();
        }
    }

    /**
     * Returns an array of environments supported by this integration.
     * May be overriden by implementing classes to add additional environements.
     * Environments should be keyed by their handle with a value representing a label e.g.
     * ['production' => 'Production', 'sandbox' => 'Sandbox'] 
     *
     * @return array
     */
    protected function environments(): array {
        return ['default' => 'Default'];
    }

    /**
     * Resolves a Page (MenuPage) instance to display the integration's settings in wp-admin.
     *
     * @return void
     */
    private function resolveMenuPage(): void {
        $integrationsPage = $this->makeItemFrom(IntegrationsPage::class, Page::class);

        if (!($integrationsPage instanceof Page)) {
            throw new \RuntimeException('Integrations page must be an instance of Page.');
        }

        $this->menuPage = $integrationsPage->subpage(function (Page $page) {
            $page->slug($this->getName('slug'));
        });
    }

    /**
     * Resolves the meros integration settings container to register this integration's on/off switch.
     *
     * @return void
     */
    private function resolveMerosIntegrationSettings(): void {
        $container = SettingsContainers::checkout(Framework::get())
            ->makeFrom('meros_integration_settings');

        if (!($container instanceof SettingsContainer)) {
            throw new \RuntimeException('The meros integrations settings container must be an instance of SettingsContainer');
        }

        $category = $this->getCategory();
        $integrationCategory = in_array($category, ['crm', 'mail', 'general'], true)
            ? $category
            : 'general';

        $container->add('boolean', function (Setting $setting) use ($integrationCategory, $container) {
            $setting->name($this->getName() . '_enabled');
            $setting->label('Enable ' . $this->getLabel());
            $setting->description($this->getDescription());
            $setting->default(false);
            $setting->field();
            $this->configureEnabledSetting($setting, $container);
            $setting->section('meros-integrations-' . $integrationCategory . '-section');
        });

        $this->enabled = $container->getItemValue($this->getName() . '_enabled', true);
        $this->merosSettings = $container;

        add_filter('meros_settings_field_title', function (string $title, string $id, Setting $setting) {
            if ($setting->getName() !== $this->getName() . '_enabled') {
                return $title;
            }

            $description = $this->getDescription();

            return  
                '<div class="meros-settings-field-title-wrapper">' .
                    '<label for="' . esc_attr($id) . '">' . esc_html($title) . '</label>' .
                    (!empty($description) ? 
                        '<div class="meros-settings-field-description"><span class="description">' . esc_html($description) . '</span></div>' : ''
                    ) .
                    '<a href="' . esc_url(admin_url('admin.php?page=meros-integrations&integration=' . $this->getName('slug'))) . '" title="Manage">Manage</a>
                </div>';
        }, 10, 3);
    }

    /**
     * Configures the integration enabled setting based on the integration's configuration.
     *
     * @param Setting           $setting
     * @param SettingsContainer $container
     *
     * @return void
     */
    private function configureEnabledSetting(Setting $setting, SettingsContainer $container): void {
        if (($this->getIntegrationConfig()['force_enabled'] ?? false) !== true) {
            return;
        }

        $field = $setting->getField();
        if ($field === null) {
            throw new \LogicException('The integration enabled setting must have a field.');
        }

        $field->disabled();
        $setting->onUpdate(fn (mixed $value, mixed $oldValue): mixed => $oldValue);
        $container->setConfigurationValue($setting->getName(), true);
    }

    /**
     * Resolves a SettingsContainer instance to store the integration's settings.
     *
     * @return void
     */
    private function resolveSettingsContainer(): void {
        $provider      = $this->getProvider();
        $containerName = 'meros_integration_settings_' . $this->getName();
        $container     = SettingsContainers::checkout($provider)->get($containerName);

        if ($container === null) {
            $container = $this->makeItem(SettingsContainer::class, [
                'name' => $containerName,
                'page' => $this->menuPage->getSlug()
            ]);
        }

        if (!($container instanceof SettingsContainer)) {
            throw new \RuntimeException('The settings container for the integration must implement the SettingsContainer interface.');
        }

        /**
         * When a setting is added to the container, this callback ensures that environment-specific versions of the setting are properly configured and displayed.
         */
        $container->onAdd(function (Setting $setting, SettingsContainer $container) {
            $name = $setting->getName();
            $label = $setting->getLabel();

            if ($name === $this->currentEnvironmentSettingName) {
                return;
            }

            $currentEnv = $this->getCurrentEnvironment();
            $environments = $this->getEnvironments();
            
            if (!Str::endsWith($name, '_' . $currentEnv)) {
                $setting->name($name . '_' . $currentEnv);
                if (count($environments) > 1) {
                    $setting->label($label . ' (' . ucfirst($currentEnv) . ')');
                }

                $settingField = $setting->getField();
                if ($settingField !== null) {
                    $newField = clone($settingField);
                    $newField->removeAttribute('data-hidden');
                    $setting->__overrideField($newField);
                }
            }

            foreach ($environments as $handle => $__) {
                if ($handle === $currentEnv) {
                    continue;
                }

                if (!$container->hasItem($name . '_' . $handle)) {
                    $envSetting = clone($setting);

                    $envSetting->name($name . '_' . $handle);
                    $envSetting->label($label . ' (' . ucfirst($handle) . ')');
                    $container->__pushItem($envSetting);
                    $this->settingEnvironments[$envSetting->getName()] = $handle;

                    $envSettingField = $envSetting->getField();
                    
                    if ($envSettingField !== null) {
                        $newField = clone($envSettingField);
                        $newField->attribute('data-hidden', true);
                        $envSetting->__overrideField($newField);
                    }

                    $this->configureSettingFromConfig($envSetting, $name, $handle);
                }
            }

            $this->settingEnvironments[$setting->getName()] = $currentEnv;
            $this->configureSettingFromConfig($setting, $name, $currentEnv);
        });

        $this->settings = $container;
    }

    /**
     * Initializes locked configuration values before settings are registered.
     *
     * @return void
     */
    private function initConfigurationValues(): void {
        $reserved = ['environments', 'allow_configuration', 'force_enabled', 'site_environment', 'allow_environment_switching'];
        $reserved = array_merge($reserved, $this->adminManagedSettings());

        foreach (array_keys($this->getEnvironments()) as $environment) {
            $config = $this->getEnvironmentConfig($environment);
            if (($config['allow_configuration'] ?? true) !== false) {
                continue;
            }

            foreach ($config as $name => $value) {
                if (!in_array($name, $reserved, true)) {
                    $this->settings->setConfigurationValue($name . '_' . $environment, $value);
                }
            }
        }
    }

    /**
     * Applies configured defaults and read-only state to a registered setting.
     *
     * @param Setting $setting The setting to configure.
     * @param string  $name The name of the setting.
     * @param string  $environment The environment for which the setting is being configured.
     *
     * @return void
     */
    private function configureSettingFromConfig(Setting $setting, string $name, string $environment): void {
        if (in_array($name, $this->adminManagedSettings(), true)) {
            return;
        }

        $integrationConfig = $this->getIntegrationConfig();
        $settingConfig = $this->getEnvironmentConfig($environment);

        if (!array_key_exists($name, $settingConfig)) {
            return;
        }

        $value = $settingConfig[$name];
        $setting->default($value);

        $allowConfiguration = $settingConfig['allow_configuration']
            ?? $integrationConfig['allow_configuration']
            ?? true;
        $field = $setting->getField();
        if ($field !== null) {
            $field->default($value);
            if ($allowConfiguration === false) {
                $field->readonly();
            }
        }
    }

    /**
     * Settings that must always be managed in wp-admin rather than configuration.
     * 
     * @return array The list of admin-managed setting names.
     */
    protected function adminManagedSettings(): array {
        return [];
    }

    /**
     * Returns this integration's merged configuration.
     */
    private function getIntegrationConfig(): array {
        $config = config('integrations.' . $this->getName(), []);
        if (!is_array($config)) {
            throw new \UnexpectedValueException("Configuration for integration '{$this->getName()}' must be an array.");
        }

        return $config;
    }

    /**
     * Retrieves the configuration for the specified environment, merged with the integration's base configuration.
     *
     * @param string $environment
     *
     * @return array
     */
    private function getEnvironmentConfig(string $environment): array {
        $integrationConfig = $this->getIntegrationConfig();
        $environments = $integrationConfig['environments'] ?? [];

        if (!is_array($environments)) {
            throw new \UnexpectedValueException("Environment configuration for integration '{$this->getName()}' must be an array.");
        }

        $environmentConfig = $environments[$environment] ?? [];
        if (!is_array($environmentConfig)) {
            throw new \UnexpectedValueException("Configuration for integration '{$this->getName()}' environment '{$environment}' must be an array.");
        }

        return array_merge(
            array_diff_key($integrationConfig, ['environments' => true]),
            $environmentConfig
        );
    }

    protected function whenConfigured(): void {
        if (empty($this->label)) {
            $this->label = Str::title(Str::replace('_', ' ', $this->name));
        }

        $this->menuPage->title($this->label);
        $this->menuPage->callback(function () {
            echo 
                '<nav class="meros-breadcrumbs" aria-label="Breadcrumb">
                    <a href="' . admin_url('admin.php?page=meros-integrations') . '">Integrations</a>
                    <span class="meros-breadcrumb-separator">/ ' . $this->getLabel() . '</span>
                </nav>';

            if (!empty($this->instructions)) {
                echo '<p class="meros-integration-instructions">' . $this->instructions . '</p>';
            }
        });

        $this->resolveMerosIntegrationSettings();
        if (method_exists($this, 'configureQueryableObjects')) {
            $this->configureQueryableObjects();
        }
        if (method_exists($this, 'initOAuthSettings')) {
            $this->initOAuthSettings();
        }
        do_action("meros_integration_configured_" . $this->name);
        $this->applySettingsOrder();
        if (method_exists($this, 'initHeartbeat')) {
            $this->initHeartbeat();
        }
    }

    // =========================================================================
    // Settings Management
    // =========================================================================

    /**
     * Returns setting names in their preferred display order.
     *
     * @return array<string> Unsuffixed setting names; omitted settings retain their relative order.
     */
    protected function settingsOrder(): array {
        return [];
    }

    /**
     * Applies the integration's preferred order to its settings field registrations.
     *
     * @return void
     */
    private function applySettingsOrder(): void {
        $order = $this->settingsOrder();
        if ($order === []) {
            return;
        }

        $positions = [$this->currentEnvironmentSettingName => -1];
        $position = 0;
        foreach ($order as $name) {
            foreach (array_keys($this->getEnvironments()) as $environment) {
                $positions[$name . '_' . $environment] = $position;
            }
            $position++;
        }

        $settings = $this->settings->getItems();
        usort($settings, fn (Setting $a, Setting $b): int =>
            ($positions[$a->getName()] ?? count($order)) <=> ($positions[$b->getName()] ?? count($order))
        );
        foreach ($settings as $setting) {
            $setting->__reorderField();
        }
    }

    /**
     * Short-hand method for adding a string setting to the integration for storing keys.
     *
     * @param string  $name
     * @param string  $label
     * @param string  $description
     * @param boolean $encrypted
     * @param string  $fieldType
     * @param array   $fieldOptions
     *
     * @return void
     */
    final protected function key(
        string $name,
        string $label,
        string $description,
        bool $encrypted = true,
        string $fieldType = 'password',
        array $fieldOptions = []
    ): void {
        $this->addStringSetting($name, $label, $description, $fieldType, $fieldOptions, $encrypted);
    }

    /**
     * Adds a string setting with an admin field.
     *
     * @param string $name
     * @param string $label
     * @param string $description
     * @param string $fieldType
     * @param array  $fieldOptions
     *
     * @return void
     */
    final protected function stringSetting(
        string $name,
        string $label,
        string $description,
        string $fieldType = 'text',
        array $fieldOptions = []
    ): void {
        $this->addStringSetting($name, $label, $description, $fieldType, $fieldOptions, false);
    }

    /**
     * Registers a string setting and its field.
     *
     * @param string $name
     * @param string $label
     * @param string $description
     * @param string $fieldType
     * @param array  $fieldOptions
     * @param bool   $encrypted
     *
     * @return void
     */
    private function addStringSetting(
        string $name,
        string $label,
        string $description,
        string $fieldType,
        array $fieldOptions,
        bool $encrypted
    ): void {
        $this->settings->add('string', function (Setting $setting) use ($name, $label, $description, $fieldType, $fieldOptions, $encrypted) {
            $setting->name($name);
            $setting->label($label);
            $setting->description($description);
            if ($encrypted) {
                $setting->encrypt();
            }
            $setting->field($fieldType, $fieldOptions);
        });
    }

    /**
     * Initialises the user-configurable settings for the integration.
     *
     * @return void
     */
    private function initSettings(): void {
        $environments = $this->getEnvironments();
        $switchAction = 'meros_switch_integration_environment';

        $this->settings()->add('string', function (Setting $setting) use ($environments, $switchAction) {
            $setting->name($this->currentEnvironmentSettingName);
            $setting->label('Current Environment');
            $setting->description('The current environment being used for connections to this service.');
            $integrationConfig = $this->getIntegrationConfig();
            $environment = $integrationConfig['site_environment'] ?? array_key_first($environments);
            if (!is_string($environment) || !array_key_exists($environment, $environments)) {
                throw new \InvalidArgumentException("Invalid configured environment for integration '{$this->getName()}'.");
            }
            $setting->default($environment);

            if (count($environments) > 1) {
                $field = $setting->field('select', ['options' => $environments])
                    ->attribute('data-meros-integration-env-switch', 'true')
                    ->attribute('data-action', $switchAction)
                    ->attribute('data-nonce', wp_create_nonce($switchAction . '_' . $this->getName()))
                    ->attribute('data-int-name', $this->getName());

                $this->configureEnvironmentSwitch($setting, $field);
            }
        });
    }

    /**
     * Determines if the integration allows environment switching.
     *
     * @return boolean
     */
    private function allowsEnvironmentSwitching(): bool {
        return ($this->getIntegrationConfig()['allow_environment_switching'] ?? true) !== false;
    }

    /**
     * Configures the environment switch for the given setting and field.
     *
     * @param Setting $setting
     * @param Field   $field
     *
     * @return void
     */
    private function configureEnvironmentSwitch(Setting $setting, Field $field): void {
        if (!$this->allowsEnvironmentSwitching()) {
            $field->disabled();
            $setting->onUpdate(fn (mixed $value, mixed $oldValue): mixed => $oldValue);
        }
    }

    /**
     * Initialises the ajax callback for handling a change to the integration's active environment.
     *
     * @return void
     */
    private function initEnvironmentSwitch(): void {
        $switchAction = "meros_switch_integration_environment_{$this->getName()}";

        add_action("wp_ajax_{$switchAction}", function () use ($switchAction) {
            if (!check_ajax_referer($switchAction, 'nonce', false)) {
                wp_send_json_error(['message' => 'Invalid request.'], 403);
                exit;
            }

            if (!$this->allowsEnvironmentSwitching()) {
                wp_send_json_error(['message' => 'Environment switching is disabled for this integration.'], 403);
                exit;
            }

            $environment = $_POST['env'] ?? null;

            if ($environment === null) {
                wp_send_json_error(['message' => "Couldn't read chosen environment name."], 403);
                exit;
            }

            $this->settings()->setItemValue($this->currentEnvironmentSettingName, $environment);
            wp_send_json_success();
            exit;
        });
    }

    /**
     * Retrieves the value of the given setting name, if provided. 
     * If not the integration's settings container is returned.
     *
     * @param string  $setting Optional. The name of the setting whose value to retrieve.
     * @param boolean $refresh Optional. If $setting is passed, set $refresh to true to retrieve the latest value of the setting from the database.
     *
     * @return mixed The value of the requested setting, if found. Or the integration's settings container.
     */
    final protected function settings(string $setting = '', bool $refresh = false): mixed {
        if (!empty($setting)) {
            if ($setting !== $this->currentEnvironmentSettingName) {
                $setting = $setting . '_' . $this->getCurrentEnvironment();
            } 

            return $this->settings->getItemValue($setting, $refresh);
        }

        return $this->settings;
    }

    /**
     * Returns the environment for a registered integration setting.
     *
     * @param string $name
     * @return string|null
     */
    final protected function settingEnvironment(string $name): ?string {
        return $this->settingEnvironments[$name] ?? null;
    }

    /**
     * Returns the active environment for the integration.
     * 
     * @param bool $refresh
     *
     * @return string
     */
    final public function getCurrentEnvironment(bool $refresh = false): string {
        if ($this->environmentOverride !== null) {
            return $this->environmentOverride;
        }

        if (empty($this->currentEnvironmentSettingName)) {
            $this->currentEnvironment = 'default';
            return 'default';
        }


        if (!empty($this->currentEnvironment) && !$refresh) {
            return $this->currentEnvironment;
        }

        $this->currentEnvironment = $this->settings($this->currentEnvironmentSettingName, true);
        return $this->currentEnvironment;
    }

    /**
     * Indicates whether this integration's configuration is managed outside wp-admin.
     */
    final public function isConfigurationLocked(?string $environment = null): bool {
        $environment ??= $this->getCurrentEnvironment();
        if (!array_key_exists($environment, $this->getEnvironments())) {
            throw new \InvalidArgumentException("Unknown environment '{$environment}' for integration '{$this->getName()}'.");
        }

        return ($this->getEnvironmentConfig($environment)['allow_configuration'] ?? true) === false;
    }

    /**
     * Temporarily selects an environment for the current request without changing saved settings.
     */
    final protected function overrideEnvironment(string $environment): void {
        if (!array_key_exists($environment, $this->getEnvironments())) {
            throw new \InvalidArgumentException("Unknown environment '{$environment}' for integration '{$this->getName()}'.");
        }

        $this->environmentOverride = $environment;
    }

    final protected function clearEnvironmentOverride(): void {
        $this->environmentOverride = null;
    }

    // =========================================================================
    // Flow actions
    // =========================================================================

    /**
     * Registers a flow action for the integration. The action can be provided as a class name or a closure.
     *
     * @param string|Closure $action
     *
     * @return static
     */
    final public function registerFlowAction(string|Closure $action): static {
        add_action("meros_integration_configured_" . $this->name, function() use ($action) {
            if ($this->ready() === false) {
                return;
            }

            if (is_string($action)) {
                $class = ClassInfo::get($action);
                if ($class->extends(FlowAction::class)) {
                    $instance = $this->makeItemFrom($action, FlowAction::class);
                    if ($instance instanceof FlowAction) {
                        $this->flowActions[$instance->getName()] = $instance;
                    }
                }
            } else {
                $instance = $this->makeItem(FlowAction::class, $action);

                if ($instance instanceof FlowAction) {
                    $this->flowActions[$instance->getName()] = $instance;
                }
            }
        });

        return $this;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Check local configuration for the current environment without contacting the service.
     * 
     * @return bool
     */
    final public function ready(?string $capability = null): bool {
        if (!$this->isEnabled(true)) {
            return false;
        }

        $this->getCurrentEnvironment(true);
        return $this->isReady($capability);
    }

    /**
     * Override to check integration-specific credentials or capabilities.
     *
     * @param string|null $capability
     *
     * @return bool
     */
    protected function isReady(?string $capability): bool {
        if ($capability !== null) {
            throw new \InvalidArgumentException("Unknown integration capability '{$capability}'.");
        }

        return !method_exists($this, 'isOAuthReady') || $this->isOAuthReady();
    }

    /**
     * Logs an error for the integration with a title, message, and optional code.
     *
     * @param string       $title
     * @param string       $message
     * @param integer|null $code
     *
     * @return void
     */
    protected function logError(string $title, string $message = '', ?int $code = null): void {
        $this->lastError = [
            'title'   => $title,
            'message' => $message,
            'code'    => $code
        ];

        Log::channel('meros-integrations')->error('Integration (' . $this->getName() . ') logged an error: ', $this->lastError);
    }

    // =========================================================================
    // Attribute Setters
    // =========================================================================

    /**
     * Sets the integration's name, which is used as its identifier.
     *
     * @param string $name
     *
     * @return static
     */
    private function name(string $name): static {
        return $this->setIdentifier($name, false);
    }

    /**
     * Sets the integration's category.
     *
     * @param string $category
     *
     * @return static
     */
    final public function category(string $category): static {
        $this->category = $category;
        return $this;
    }

    /**
     * Sets the instructions for the integration.
     *
     * @param string $instructions
     *
     * @return static
     */
    final public function instructions(string $instructions): static {
        $this->instructions = wp_kses_post($instructions);
        return $this;
    }

    // =========================================================================
    // Getters
    // =========================================================================

    /**
     * Determines whether the integration is currently enabled.
     *
     * @return boolean
     */
    final public function isEnabled(bool $refresh = false): bool {
        if ($refresh) {
            $this->enabled = (bool) $this->merosSettings->getItemValue($this->getName() . '_enabled', true);
        }

        return $this->enabled;
    }

    /**
     * Retrieves the integration's name, which is used as its identifier.
     *
     * @param string $format
     * 
     * @return string
     */
    final public function getName(string $format = 'default'): string {
        return $this->getIdentifier($format);
    }

    /**
     * Retrieves the integration's category.
     *
     * @return string
     */
    final public function getCategory(): string {
        if ($this instanceof Mailer) {
            return 'mail';
        }
        if ($this instanceof CRM) {
            return 'crm';
        }
        return $this->category;
    }

    /**
     * Retrieves the instance of the Page (MenuPage) associated with this integration.
     *
     * @return Page
     */
    final protected function getPage(): Page {
        return $this->menuPage;
    }

    /**
     * Returns the integration's environments array.
     *
     * @return array
     */
    final public function getEnvironments(): array {
        return $this->environments;
    }

    /**
     * Returns whether the integration has any defined environments.
     *
     * @return boolean
     */
    final public function hasEnvironments(): bool {
        return !empty($this->environments);
    }

    /**
     * Returns an instance of HttpClient for making HTTP requests.
     *
     * @return HttpClient
     */
    protected function httpClient(): HttpClient {
        return $this->httpClient;
    }
}