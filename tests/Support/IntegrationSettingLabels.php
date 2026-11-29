<?php

namespace MM\Meros\Tests\Support {

use MM\Meros\Contracts\Features\Admin\Setting;
use MM\Meros\Contracts\Features\Integrations\Integration;
use MM\Meros\Contracts\Features\Integrations\Interfaces\CRM;
use MM\Meros\Contracts\Features\Integrations\Interfaces\ExternalRecords;
use MM\Meros\Contracts\Features\Integrations\Concerns\QueriesExternalRecords;
use MM\Meros\Contracts\Features\Integrations\Interfaces\Mailer;
use MM\Meros\Contracts\Features\Components\Field;
use MM\Meros\App\Components\Fields\TextArea;

class LabelTestIntegration extends Integration {
    public function initialiseForTest(array $environments, string $current): void {
        $this->identifier('name', 'snake');
        $this->name = 'label_test';
        $this->environments = $environments;
        $this->currentEnvironment = $current;
        $this->currentEnvironmentSettingName = 'label_test_current_environment';
    }
}

class LabelTestSetting extends Setting {
    public function initialiseForTest(string $name, string $label): void {
        $this->identifier('name', 'snake');
        $this->name = $name;
        $this->label = $label;
    }
}

class ConfigureSettingsTestIntegration extends LabelTestIntegration {
    /**
     * @return void
     */
    protected function configure(): void {
        $this->stringSetting('tenant_id', 'Tenant ID', 'Tenant identifier.');
    }
}

class OrderedSettingsTestIntegration extends LabelTestIntegration {
    /**
     * @return array<string>
     */
    protected function settingsOrder(): array {
        return ['base_url', 'client_id', 'client_secret', 'sf_invokable_flows', 'queryable_objects'];
    }
}

class ExternalRecordsTestIntegration extends LabelTestIntegration implements ExternalRecords {
    use QueriesExternalRecords;

    protected function loadExternalObjectFields(string $objectName): ?array { return [['name' => $objectName]]; }
    protected function getExternalRecords(array $query, bool|array $collect): object|array|null { return null; }
    protected function getFirstExternalRecord(array $query, bool $asObject): object|array|null { return null; }
    protected function createExternalRecord(array $query, array $data): ?object { return null; }
    protected function updateExternalRecord(array $query, array $data): bool { return false; }
}

class CrmCategoryTestIntegration extends ExternalRecordsTestIntegration implements CRM {}

class MailCategoryTestIntegration extends LabelTestIntegration implements Mailer {
    public function sendMail(array $to, string $subject, string $body, array $cc = [], array $bcc = [], bool $html = false): bool {
        return true;
    }

    public function prefersHTML(): bool {
        return false;
    }
}

class ShorthandTestSetting extends LabelTestSetting {
    public \Closure|array $fieldOptions = [];

    public function field(?string $type = null, \Closure|array $callbackOrProps = []): Field {
        $field = (new \ReflectionClass(TextArea::class))->newInstanceWithoutConstructor();
        $field->handle = $type ?? '';
        (new \ReflectionProperty(Field::class, 'dataType'))->setValue($field, 'string');
        $this->fieldOptions = $callbackOrProps;
        (new \ReflectionProperty(\MM\Meros\Contracts\Features\Data\DataItem::class, 'field'))->setValue($this, $field);
        return $field;
    }

}

class RequiredRenderField extends TextArea {
    public function html(array $properties = [], bool $mergeProperties = false): string {
        return $this->isRequired() ? 'required' : 'optional';
    }
}
}

namespace {
    if (!function_exists('add_action')) {
        function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void {
            $GLOBALS['labelTestHooks'][$hook][$priority][] = $callback;
        }
    }

    if (!function_exists('remove_action')) {
        function remove_action(string $hook, callable $callback, int $priority = 10): void {
            foreach ($GLOBALS['labelTestHooks'][$hook][$priority] ?? [] as $key => $registered) {
                if ($registered === $callback) {
                    unset($GLOBALS['labelTestHooks'][$hook][$priority][$key]);
                }
            }
        }
    }

    if (!function_exists('add_settings_section')) {
        function add_settings_section(string $id, string $title, callable|string $callback, string $page): void {}
    }

    if (!function_exists('add_settings_field')) {
        function add_settings_field(string $id, string $title, callable $callback, string $page, string $section, array $args): void {
            $GLOBALS['labelTestFields'][$page][$section][] = $id;
        }
    }

    if (!function_exists('apply_filters')) {
        function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
            return $value;
        }
    }

    if (!function_exists('esc_attr')) {
        function esc_attr(string $value): string {
            return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        }
    }

    if (!function_exists('wp_kses_post')) {
        function wp_kses_post(string $content): string {
            return $content;
        }
    }
}
