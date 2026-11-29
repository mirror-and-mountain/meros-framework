<?php

namespace MM\Meros\Tests\Support {
    use MM\Meros\Contracts\Features\Admin\SettingsContainer;
    use MM\Meros\Contracts\Features\Integrations\Integration;
    use MM\Meros\Contracts\Features\Integrations\Concerns\UsesOAuth;
    use MM\Meros\Support\HttpClient;
    use Illuminate\Http\Client\Response;
    use GuzzleHttp\Psr7\Response as GuzzleResponse;

    class ReadinessHttpClient extends HttpClient {
        public array $requests = [];
        public int $status = 503;
        public string $body = '{}';

        public function send(array $request): Response {
            $this->requests[] = $request;
            return new Response(new GuzzleResponse($this->status, [], $this->body));
        }
    }

    class ReadinessSettings extends SettingsContainer {
        public function initialiseForTest(string $name): void {
            $this->identifier('name', 'snake');
            $this->name = $name;
        }
    }

    class SwitchTestSettings extends ReadinessSettings {
        public array $writes = [];

        public function setItemValue(string $key, mixed $value): void {
            $this->writes[$key] = $value;
        }
    }

    class ReadinessOAuth extends Integration {
        use UsesOAuth;
        public array $errors = [];
        public function initialiseForTest(string $name, SettingsContainer $settings): void {
            $this->identifier('name', 'snake');
            $this->name = $name;
            $this->settings = $settings;
            $this->merosSettings = $settings;
            $this->environments = ['sandbox' => 'Sandbox', 'production' => 'Production'];
            $this->currentEnvironmentSettingName = $name . '_current_environment';
        }

        protected function getAuthorizationUrl(): string {
            return 'https://authorization.example.test/authorize';
        }

        protected function getTokenRequestEndpoint(): string {
            return 'https://authorization.example.test/token';
        }

        protected function logError(string $title, string $message = '', ?int $code = null): void {
            $this->errors[] = [$title, $message, $code];
        }
    }

    class PublicReadinessOAuth extends ReadinessOAuth {
        protected function tokenAuthenticationMethod(): string {
            return 'none';
        }
    }

    class BasicReadinessOAuth extends ReadinessOAuth {
        protected function tokenAuthenticationMethod(): string {
            return 'client_secret_basic';
        }
    }

    class JsonReadinessOAuth extends ReadinessOAuth {
        protected function getTokenRequestFormat(): string {
            return 'json';
        }
    }

    class JsonRefreshReadinessOAuth extends ReadinessOAuth {
        protected function getRefreshTokenRequestFormat(): string {
            return 'json';
        }
    }
}

namespace {
    if (!function_exists('admin_url')) {
        function admin_url(string $path): string {
            return 'https://example.test/wp-admin/' . $path;
        }
    }

    if (!function_exists('esc_html')) {
        function esc_html(string $value): string {
            return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        }
    }

    if (!defined('MINUTE_IN_SECONDS')) {
        define('MINUTE_IN_SECONDS', 60);
    }
    class IntegrationAjaxResponse extends \RuntimeException {
        public function __construct(public bool $success, public array $data = [], public int $status = 200) {
            parent::__construct();
        }
    }

    if (!function_exists('add_action')) {
        function add_action(string $hook, callable $callback): void {
            $GLOBALS['integrationActions'][$hook] = $callback;
        }
    }

    if (!function_exists('check_ajax_referer')) {
        function check_ajax_referer(string $action, string $queryArg, bool $stop): bool {
            return true;
        }
    }

    if (!function_exists('wp_send_json_error')) {
        function wp_send_json_error(array $data, int $status = 200): never {
            throw new IntegrationAjaxResponse(false, $data, $status);
        }
    }

    if (!function_exists('wp_send_json_success')) {
        function wp_send_json_success(): never {
            throw new IntegrationAjaxResponse(true);
        }
    }

    if (!function_exists('current_user_can')) {
        function current_user_can(string $capability): bool {
            return $GLOBALS['canManageIntegrations'] ?? true;
        }
    }

    if (!function_exists('set_transient')) {
        function set_transient(string $name, mixed $value, int $expiration = 0): bool {
            $GLOBALS['transients'][$name] = $value;
            return true;
        }
    }

    if (!function_exists('get_transient')) {
        function get_transient(string $name): mixed {
            return $GLOBALS['transients'][$name] ?? false;
        }
    }

    if (!function_exists('delete_transient')) {
        function delete_transient(string $name): bool {
            unset($GLOBALS['transients'][$name]);
            return true;
        }
    }

    function get_option(string $name, mixed $default = false): mixed {
        return $GLOBALS['options'][$name] ?? $default;
    }
    function get_current_user_id(): int {
        return $GLOBALS['userId'];
    }
}
