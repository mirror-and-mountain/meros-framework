<?php

namespace MM\Meros\App;

use Illuminate\Support\Str;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

use MM\Meros\Contracts\Provider;

use MM\Meros\Registers\Admin\SettingsContainers;

use MM\Meros\Contracts\Features\Admin\Setting;
use MM\Meros\Contracts\Features\Admin\SettingsContainer;
use MM\Meros\Contracts\Features\Integrations\Interfaces\Mailer;
use MM\Meros\Contracts\Features\Content\PostType;

use MM\Meros\Contracts\Providers\Concerns\IsNonFrameworkProvider;
use MM\Meros\Contracts\Providers\Concerns\IsNonPackageProvider;

use MM\Meros\Contracts\Features\Data\TableCreator;
use MM\Meros\Support\Sanitizer;
use MM\Meros\Support\SchemaManager;

use MM\Meros\App\Components\Fields\Repeater;
use MM\Meros\App\Components\Fields\Select;


use MM\Meros\App\Models\Migration as TrackedMigration;
use MM\Meros\App\Models\Option;

use MM\Meros\Facades\Integrations;
use MM\Meros\Facades\Content\PostTypes;

abstract class BaseTheme extends Provider {
    use IsNonFrameworkProvider, IsNonPackageProvider;

    // =========================================================================
    // Initialisation
    // =========================================================================
    
    final protected function init(): void {
        $themeInfo = \wp_get_theme();

        $this->setName($themeInfo->get('Name'));
        $this->setDescription($themeInfo->get('Description'));
        $this->setAuthor($themeInfo->get('Author'));
        $this->setAuthorUrl($themeInfo->get('AuthorURI'));
        $this->setPath(\get_stylesheet_directory());
        $this->setUri(\get_stylesheet_directory_uri());

        // Enable classic menu editor.
        add_theme_support('menus');
        $this->enqueueStyleSheet();
    }

    /**
     * Used here to configure theme settings provided by the framework in addition to any settings already registered by the theme.
     * These settings include options that relate to the theme's behavior on deactivation, such as whether to uninstall all custom tables or reset all settings.
     *
     * @return void
     */
    final public function whenConfigured(): void {
        // Adds mail-related settings to the theme's settings container.
        $this->addMailSettings();
        // Adds API-related settings to the theme's settings container.
        $this->addApiSettings();
        // Adds framework settings to the theme's settings container.
        $this->addMerosSettings();

        // Fires when the theme is activated, triggering any necessary setup actions.
        add_action('after_switch_theme', function () {
            $this->__whenThemeActivated();
        });

        // Fires when the theme is deactivated, triggering any necessary cleanup actions.
        add_action('switch_theme', function () {
            $this->__whenThemeDeactivated();
        });
    }

    /**
     * Adds mail-related settings to the theme's settings container.
     *
     * @return void
     */
    private function addMailSettings(): void {
        $mailers = Integrations::getMailers(true, true);

        if ($mailers->isNotEmpty()) {
            $options = array_merge(['default' => 'Default'], $mailers->mapWithKeys(function ($mailer) {
                return [$mailer->getName() => $mailer->getLabel()];
            })->toArray());

            $this->settings()->add('string', function (Setting $setting) use ($options) {
                $setting->name('default_admin_mailer');
                $setting->label('Default Admin Mailer');
                $setting->description('Select the mailer for emails addressed to the site\'s administration email address. Failed sends and messages with attachments, named recipients or unsupported headers use the WordPress default mailer. The "Default" option always uses the WordPress default mailer.');
                $setting->default('default');
                $setting->field('select', function (Select $field) use ($options) {
                    $field->options($options);
                });
                $setting->section('meros-mail-section');
            });

            $this->settings()->add('string', function (Setting $setting) use ($options) {
                $setting->name('default_transactional_mailer');
                $setting->label('Default Transactional Mailer');
                $setting->description('Select the mailer for emails not addressed to the site\'s administration email address, such as password resets and account notifications. Failed sends and messages with attachments, named recipients or unsupported headers use the WordPress default mailer. The "Default" option always uses the WordPress default mailer.');
                $setting->default('default');
                $setting->field('select', function (Select $field) use ($options) {
                    $field->options($options);
                });
                $setting->section('meros-mail-section');
            });

            add_action('meros_framework_booted', function () {
                $this->configureMailTransport();
            });
        }
    }

    /**
     * Configures the mail transport for the theme based on the selected mailers.
     *
     * @return void
     */
    private function configureMailTransport(): void {
        add_action('wp_mail_succeeded', function (array $mailData): void {
            Log::channel('meros-mail-logs')->info('PHP mailer send succeeded:', [
                'to' => $mailData['to'],
                'subject' => $mailData['subject'],
            ]);
        });

        $mailers = [];
        foreach (['admin', 'transactional'] as $type) {
            $mailerID = $this->getSettingValue('default_' . $type . '_mailer');

            if (!is_string($mailerID) || $mailerID === '' || $mailerID === 'default') {
                continue;
            }

            try {
                $mailer = Integrations::getMailer($mailerID);
            } catch (\InvalidArgumentException $e) {
                Log::channel('meros-mail-logs')->warning('Unable to configure the ' . $type . ' mailer: ' . $e->getMessage());
                continue;
            }

            if ($mailer instanceof Mailer && $mailer->ready()) {
                $mailers[$type] = $mailer;
            }
        }

        if ($mailers === []) {
            return;
        }

        add_filter('pre_wp_mail', function (mixed $pre, array $atts) use ($mailers): mixed {
            if ($pre !== null || !empty($atts['attachments']) || !empty($atts['embeds'])) {
                return $pre;
            }

            $parseRecipients = static function (array|string $recipients): ?array {
                if ($recipients === '') {
                    return [];
                }
                $addresses = [];
                foreach (is_array($recipients) ? $recipients : explode(',', $recipients) as $recipient) {
                    if (!is_string($recipient) || strpbrk($recipient, "\r\n") !== false) {
                        return null;
                    }
                    $address = trim($recipient);
                    if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                        return null;
                    }
                    $addresses[] = $address;
                }
                return $addresses;
            };

            $to = $parseRecipients($atts['to']);
            $adminEmail = get_option('admin_email');
            if ($to === null || $to === []) {
                return null;
            }

            $type = is_string($adminEmail) && in_array(strtolower($adminEmail), array_map('strtolower', $to), true)
                ? 'admin'
                : 'transactional';
            $mailer = $mailers[$type] ?? null;
            if ($mailer === null || !$mailer->ready()) {
                return null;
            }

            $cc = [];
            $bcc = [];
            $html = false;
            $headers = $atts['headers'] ?? [];
            if (is_string($headers)) {
                $headers = explode("\n", str_replace("\r\n", "\n", $headers));
            }
            foreach ($headers as $header) {
                if (trim($header) === '') {
                    continue;
                }
                if (strpbrk($header, "\r\n") !== false || !str_contains($header, ':')) {
                    return null;
                }
                [$name, $value] = array_map('trim', explode(':', $header, 2));
                switch (strtolower($name)) {
                    case 'cc':
                    case 'bcc':
                        $recipients = $parseRecipients($value);
                        if ($recipients === null) {
                            return null;
                        }
                        if (strtolower($name) === 'cc') {
                            $cc = array_merge($cc, $recipients);
                        } else {
                            $bcc = array_merge($bcc, $recipients);
                        }
                        break;
                    case 'content-type':
                        if (!preg_match('/^text\/(plain|html)(?:;\s*charset="?UTF-8"?)?$/i', $value, $matches)) {
                            return null;
                        }
                        $html = strtolower($matches[1]) === 'html';
                        break;
                    case 'mime-version':
                        if ($value !== '1.0') {
                            return null;
                        }
                        break;
                    default:
                        // The integration cannot preserve arbitrary headers.
                        return null;
                }
            }

            if ($mailer->prefersHTML() && !$html) {
                $atts['message'] = nl2br($atts['message']);
                $html = true;
            }

            try {
                $result = $mailer->sendMail($to, $atts['subject'], $atts['message'], $cc, $bcc, $html) ? true : null;
                if ($result === null) {
                    Log::channel('meros-mail')->error(ucfirst($type) . ' mailer send failed; falling back to WordPress.');
                    return null;
                } else {
                    Log::channel('meros-mail')->info(ucfirst($type) . ' mailer send succeeded:', ['to' => $to, 'subject' => $atts['subject']]);
                    return true;
                }
            } catch (\Throwable $e) {
                Log::channel('meros-mail')->error(ucfirst($type) . ' mailer send failed; falling back to WordPress.', ['exception' => $e]);
                return null;
            }
        }, 10, 2);
    }

    /**
     * Adds API settings for Meros, including API key management and scopes.
     *
     * @return void
     */
    private function addAPISettings(): void {
        $this->settings()->add('object', function (Setting $setting) {
            $setting->name('meros_api_keys');
            $setting->label('Meros API Keys');
            $setting->description('Stored Meros API keys.');
        });

        $this->settings()->add('object', function (Setting $setting) {
            $setting->name('meros_api_keys_configuration');
            $setting->label('Meros API Keys');
            $setting->description('Manage your Meros API keys here.');
            $setting->field('repeater', function (Repeater $field) {
                $field->allowReorder(false);
                $field->field('text', [
                    'name'  => 'meros_api_key_label',
                    'label' => 'Key Label'
                ]);

                $field->field('select', [
                    'name'     => 'meros_api_key_scopes',
                    'label'    => 'Scopes',
                    'multiple' => true
                ]);

                $field->field('checkbox', [
                    'name'     => 'meros_api_key_generated',
                    'label'    => 'Generated',
                    'toggle'   => true,
                    'disabled' => true
                ]);
            });
            $setting->section('meros-api-settings-section');
        });

        add_filter('pre_update_option_' . $this->settings()->getName(true), function ($settings, $oldSettings) {
            return self::prepareAPIKeySettings($settings, $oldSettings);
        }, 20, 2);

        add_action('admin_init', function (): void {
            $optionName = $this->settings()->getName(true);
            $settings = get_option($optionName);
            if (!is_array($settings) || !is_array($settings['meros_api_keys'] ?? null)) {
                return;
            }

            foreach ($settings['meros_api_keys'] as $key) {
                if (!is_string($key) || !Crypt::appearsEncrypted($key)) {
                    // The option sanitizer normalizes array keys; use the original keys from the old option.
                    unset($settings['meros_api_keys']);
                    update_option($optionName, $settings);
                    break;
                }
            }
        }, 20);

        add_action('admin_notices', function (): void {
            self::renderAPIKeyNotice($this->settings()->getName(true));
        });

        /**
         * Provides read/write options for Meros API key scopes based on available post types.
         */
        add_filter('meros_admin_select_options', function (array $options, string $name) {
            if (Str::contains($name, 'meros_api_key_scopes')) {
                $pts = PostTypes::all();
                $options = [];

                if ($pts instanceof Collection && $pts->isNotEmpty()) {
                    $pts = $pts->filter(fn (PostType $pt): bool => $pt->isShownInMerosRest())
                        ->mapWithKeys(fn (PostType $pt) => [$pt->getHandle() => $pt->getLabel()])->toArray();

                    foreach ($pts as $key => $label) {
                        if ($label === '') {
                            $label = Str::title($key);
                        }
                        $options['read_' . $key] = 'Read ' . $label;
                        $options['write_' . $key] = 'Write ' . $label;
                    }
                }
            }

            return $options;
        }, 10, 2); // Add the filter with priority 10 and 2 arguments
    }

    /**
     * Updates API key data as part of the same theme settings option write.
     *
     * @param array $settings The incoming theme settings.
     * @param mixed $oldSettings The previous theme settings.
     * @return array The settings with their API key data synchronized.
     */
    private static function prepareAPIKeySettings(array $settings, mixed $oldSettings): array {
        $value = $settings['meros_api_keys_configuration'] ?? [];
        if (!is_array($value)) {
            $value = [];
        }
        unset($value[-1]);

        $storedKeys = $settings['meros_api_keys'] ?? $oldSettings['meros_api_keys'] ?? [];
        if (!is_array($storedKeys)) {
            throw new \UnexpectedValueException('Stored API keys must be an array.');
        }
        $oldKeys = $oldSettings['meros_api_keys'] ?? null;
        if (is_array($oldKeys) && $storedKeys === Sanitizer::sanitize($oldKeys, ['type' => 'object'])) {
            $storedKeys = $oldKeys;
        }
        $newlyGeneratedKeys = [];

        $labels = array_map(fn($config) => (string) ($config['meros_api_key_label'] ?? ''), $value);
        foreach ($storedKeys as $label => $key) {
            if (!in_array((string) $label, $labels, true)) {
                unset($storedKeys[$label]);
            }
        }

        if ($value !== ($oldSettings['meros_api_keys_configuration'] ?? [])) {
            foreach ($value as $index => $config) {
                $label = $config['meros_api_key_label'] ?? '';
                if (!isset($storedKeys[$label])) {
                    $storedKeys[$label] = 'meros_' . bin2hex(random_bytes(32));
                    $newlyGeneratedKeys[] = $label;
                }
                $value[$index]['meros_api_key_generated'] = true;
            }
        }

        foreach ($storedKeys as $label => $key) {
            if (!is_string($key) || $key === '') {
                throw new \UnexpectedValueException('Stored API keys must be non-empty strings.');
            }
            if (!Crypt::appearsEncrypted($key)) {
                $storedKeys[$label] = Crypt::encryptString($key);
            }
        }

        if ($newlyGeneratedKeys !== []) {
            self::queueAPIKeyNotice($newlyGeneratedKeys, $storedKeys);
        }

        $settings['meros_api_keys_configuration'] = $value;
        $settings['meros_api_keys'] = $storedKeys;
        return $settings;
    }

    /**
     * Queues fingerprints of newly generated keys for the current login session.
     *
     * @param array $labels The newly generated key labels.
     * @param array $storedKeys The encrypted keys being saved.
     * @return void
     */
    private static function queueAPIKeyNotice(array $labels, array $storedKeys): void {
        $userId = get_current_user_id();
        $token = wp_get_session_token();
        if ($userId <= 0 || $token === '' || !current_user_can('manage_options')) {
            throw new \RuntimeException('API keys can only be generated in an authorized admin session.');
        }

        $transient = 'meros_api_keys_' . hash('sha256', $userId . ':' . $token);
        $pending = get_transient($transient);
        $pending = is_array($pending) ? $pending : [];
        foreach ($labels as $label) {
            $pending[$label] = hash('sha256', $storedKeys[$label]);
        }

        if (!set_transient($transient, $pending, 3600)) {
            throw new \RuntimeException('Could not prepare the one-time API key notice.');
        }
    }

    /**
     * Displays and consumes the current session's saved API keys on the settings page.
     *
     * @param string $optionName The theme settings option name.
     * @return void
     */
    private static function renderAPIKeyNotice(string $optionName): void {
        if (($_GET['page'] ?? '') !== 'meros-theme-settings' || !current_user_can('manage_options')) {
            return;
        }

        $userId = get_current_user_id();
        $token = wp_get_session_token();
        if ($userId <= 0 || $token === '') {
            return;
        }

        $transient = 'meros_api_keys_' . hash('sha256', $userId . ':' . $token);
        $pending = get_transient($transient);
        if (!is_array($pending) || $pending === []) {
            return;
        }

        $settings = get_option($optionName);
        $storedKeys = is_array($settings) ? ($settings['meros_api_keys'] ?? []) : [];
        $keys = [];
        foreach ($pending as $label => $fingerprint) {
            $encrypted = $storedKeys[$label] ?? null;
            if (is_string($encrypted) && is_string($fingerprint) && hash_equals($fingerprint, hash('sha256', $encrypted))) {
                $keys[$label] = Crypt::decryptString($encrypted);
            }
        }

        if (!delete_transient($transient)) {
            throw new \RuntimeException('Could not consume the one-time API key notice.');
        }

        if ($keys === []) {
            return;
        }

        echo '<div class="notice notice-success"><p>Save these API keys somewhere safe. They will not be shown again.</p><ul>';
        foreach ($keys as $label => $key) {
            echo '<li><strong>' . esc_html((string) $label) . ':</strong> <code>' . esc_html($key) . '</code></li>';
        }
        echo '</ul></div>';
    }

    /**
     * Adds Meros framework settings to the theme's settings container, allowing users to 
     * configure certain behaviors of framework.
     *
     * @return void
     */
    private function addMerosSettings(): void {
        // Deactivation preferences
        $this->settings()->add('boolean', function (Setting $setting) {
            $setting->name('meros_reset_settings_on_deactivate');
            $setting->label('Reset All Settings On Theme Deactivation');
            $setting->description($this->getMerosSettingDescription('meros_reset_settings_on_deactivate', 'deactivation'));
            $setting->default(false);
            $setting->field();
            $setting->section('meros-theme-settings-section');
        });

        $this->settings()->add('boolean', function (Setting $setting) {
            $setting->name('meros_uninstall_all_tables_on_deactivate');
            $setting->label('Reset All Customisations On Theme Deactivation');
            $setting->description($this->getMerosSettingDescription('meros_uninstall_all_tables_on_deactivate', 'deactivation'));
            $setting->default(false);
            $setting->field();
            $setting->section('meros-theme-settings-section');
        });
    }

    /**
     * Gets descriptions for specific Meros settings to be shown in the wp-admin ui.
     *
     * @param string $settingName
     * @param string $type
     *
     * @return string
     */
    private function getMerosSettingDescription(string $settingName, string $type = ''): string {
        if ($type === 'deactivation') {
            $message = $settingName === 'meros_uninstall_all_tables_on_deactivate' 
                ? 'uninstall all custom tables registered by the meros framework, the theme, and any meros packages' 
                : 'reset all meros settings stored in the database, including settings for the theme and any meros packages';

            return 'Toggling this setting on will ' . $message . ' when the theme is deactivated. This action will likely lead to data loss, so use with caution and always make sure your site is backed-up.';
        }

        if ($settingName === 'meros_forms_enabled') {
            return 'Toggling this setting on will enable the Meros Forms feature, allowing you to create and manage forms within your theme. <a href="https://docs.merosframework.com/forms" target="_blank">Learn more</a>.';
        }

        return '';
    }

    /**
     * Fires when the theme is deactivated, triggering any necessary cleanup actions.
     *
     * @return void
     */
    final protected function whenThemeDeactivated(): void {
        $removeAllTablesOnDeactivate = $this->getConfigurationValue('meros_uninstall_all_tables_on_deactivate', true);
        $resetAllSettingsOnDeactivate = $this->getConfigurationValue('meros_reset_settings_on_deactivate');

        if ($removeAllTablesOnDeactivate) {
            $this->uninstallAllMerosTables();
        }

        if ($resetAllSettingsOnDeactivate) {
            $this->removeAllMerosSettings();
        }
    }

    /**
     * Removes all Meros settings from the database.
     *
     * @return void
     */
    private function removeAllMerosSettings(): void {
        Option::where('option_name', 'LIKE', 'meros_%')->delete();
    }

    /**
     * Uninstalls all Meros tables from the database.
     *
     * @return void
     */
    private function uninstallAllMerosTables(): void {
        $migrationTableInstalled = SchemaManager::trackingTableExists();

        if ($migrationTableInstalled) {
            $migrations = TrackedMigration::where('type', 'create')->orderBy('id', 'desc')->get();

            $migrations->each(function (TrackedMigration $trackedMigration) {
                $path = $trackedMigration->path;
                if (!Str::startsWith($path, $this->getPath())) {
                    $path = trailingslashit($this->getPath()) . $trackedMigration->path;
                }

                $migration = include($path);

                if ($migration instanceof TableCreator) {
                    $migration->__init();
                    $migration->down($trackedMigration->related_table);
                }
            });
        }
    }

    /**
     * Enqueues the theme's stylesheet
     * 
     * @return void
     */
    private function enqueueStyleSheet(): void {
        $handle  = $this->getHandle() . '_style'; // e.g. meros_style.
        $uri     = get_stylesheet_uri();
        $version = filemtime(trailingslashit(get_stylesheet_directory()) . 'style.css');

        add_action('wp_enqueue_scripts', function () use ($handle, $uri, $version) {
            wp_enqueue_style(
                $handle,
                $uri,
                [],
                $version
            );
        });

        add_action('enqueue_block_editor_assets', function () use ($handle, $uri, $version) {
            wp_enqueue_style(
                $handle,
                $uri,
                [],
                $version
            );
        });
    }

    // =========================================================================
    // Settings Management
    // =========================================================================
    /**
     * Resolves the settings container for the theme.
     *
     * @param SettingsContainers $register The SettingsContainers register.
     *
     * @return SettingsContainer The settings container for the theme.
     */
    final public function resolveSettingsContainer(SettingsContainers $register): SettingsContainer {
        $container = $register->get('meros_theme_settings', null, false) ?? 
            $register->makeFrom('meros_theme_settings');

        $hasRegisteredTables = $this->hasRegisteredTables();

        if ($hasRegisteredTables) {
            $themeSettingsPage = $this->menuPages()->get('meros-theme-settings');

            if ($themeSettingsPage === null) {
                $themeSettingsPage = $this->menuPages()->makeFrom('meros-theme-settings');
            }

            $this->initTableManagementPage($themeSettingsPage);
        }

        return $container;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Adds a Wordpress theme support.
     * 
     * @param  string $support
     * @param  mixed  ...$args
     * 
     * @return void
     */
    final protected function addThemeSupport(string $support, mixed ...$args): void {
        add_theme_support($support, $args);
    }
}
