<?php

namespace MM\Meros\Contracts\Features\Integrations\Concerns;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Str;
use Carbon\Carbon;

use MM\Meros\Contracts\Features\Admin\Page;

use MM\Meros\App\Models\ExternalConnection;
use MM\Meros\Facades\Support\Context;

use MM\Meros\Facades\Components\Fields;
use MM\Meros\App\Components\Fields\Repeater;

trait UsesOAuth {
    private const ENVIRONMENT_STATE_PREFIX = 'meros_env_';
    private const AUTHORIZATION_STATE_TTL = 600;

    protected string $clientIdLabel = 'Client ID';
    protected string $clientIdDescription = "The application's client ID.";
    protected string $clientIdPlaceholder = '';
    protected string $clientIdDefault = '';
    protected string $clientSecretLabel = 'Client Secret';
    protected string $clientSecretDescription = "The application's client secret.";
    protected string $clientSecretPlaceholder = '';
    protected string $clientSecretDefault = '';

    protected array $authorizationErrorKeys = [
        'error',
        'error_description',
        'error_code'
    ];

    // ===================================================================================
    // Configuration for the integration's connections
    // ===================================================================================

    /**
     * Whether the integration should use PKCE (RFC 7636).
     *
     * @var boolean
     */
    private bool $usesPKCE = false;

    /**
     * Whether the integration schedules a heartbeat to keep access tokens valid.
     *
     * @var boolean
     */
    private bool $usesRefreshHeartbeat = false;

    /**
     * The age a token should be (in hours) before a heartbeat will attempt to refresh it.
     *
     * @var integer
     */
    private int $heartbeatTokenAgeHours = 120;

    // ===================================================================================
    // Initialisation
    // ===================================================================================

    /**
     * Initializes the OAuth callback and connection lifecycle.
     *
     * @return void
     */
    final protected function initOAuth(): void {
        $this->initAuthorisationCallback();
        $this->initAuthorisationReturnCallback();
        $this->initRevokeConnectionCallback();
    }

    /**
     * Loads connections for the current environment, or reports a missing table.
     *
     * @return array|null
     */
    private function loadConnections(): ?array {
        $model = new ExternalConnection();
        if (!$model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
            $this->logError(
                'OAuth connection table missing',
                'Install the framework tables before configuring OAuth connections.'
            );
            return null;
        }

        return $model->newQuery()->where('integration_id', $this->getName())
            ->where('environment', $this->getCurrentEnvironment())
            ->get()
            ->toArray();
    }

    /**
     * Initialises the callback for starting the integration's authorisation flow.
     *
     * @return void
     */
    private function initAuthorisationCallback(): void {
        $name   = $this->getName();
        $action = "meros_integration_oauth_start_{$name}";

        add_action("wp_ajax_{$action}", function () use ($action) {
            if (!check_ajax_referer($action, 'nonce', false)) {
                wp_send_json_error(['message' => 'Invalid request.'], 403);
                exit;
            }

            $authUrl = $this->startAuthFlow();
            if (empty($authUrl)) {
                wp_send_json_error(['message' => 'Could not generate authorisation URL.'], 400);
                exit;
            }

            wp_send_json_success([
                'authorisation_url' => $authUrl
            ]);
            exit;
        });
    }

    /**
     * Sets the callback url and handler for the integration's authorisation callback.
     *
     * @return void
     */
    private function initAuthorisationReturnCallback(): void {
        $name = $this->getName();
        $hook = "admin_post_meros_integration_oauth_authorisation_callback_{$name}";

        add_action($hook, function () {
            $this->authorise();
        });
    }

    /**
     * Initialises the callback for revoking an existing connection for this integration.
     *
     * @return void
     */
    private function initRevokeConnectionCallback(): void {
        $action = "meros_integration_revoke_connection_{$this->getName()}";

        add_action("wp_ajax_{$action}", function () use ($action) {
            if (!check_ajax_referer($action, 'nonce', false)) {
                wp_send_json_error(['message' => 'Invalid request.'], 403);
                exit;
            }

            if (!current_user_can('manage_options')) {
                wp_send_json_error(['message' => 'You cannot manage integration connections.'], 403);
                exit;
            }

            $connectionId = $_POST['connection_id'] ?? null;

            if (!$connectionId) {
                wp_send_json_error(['message' => 'Connection ID is required.'], 400);
                exit;
            }

            $connection = ExternalConnection::where('integration_id', $this->getName())->find($connectionId);

            if (!$connection) {
                wp_send_json_error(['message' => 'Connection not found.'], 404);
                exit;
            }

            if (in_array($connection->status, ['revoked', 'expired'], true)) {
                $connection->delete();
                wp_send_json_success(['message' => 'Connection deleted successfully.']);
                exit;
            }

            // Here you would typically call the external service's revoke endpoint
            // For now, we'll just mark the connection as revoked in the database
            $connection->is_active = false;
            $connection->status = 'revoked';
            $connection->status_reason = 'Revoked by user';
            $connection->revoked_at = now();
            $connection->save();

            wp_send_json_success(['message' => 'Connection revoked successfully.']);
            exit;
        });
    }

    /**
     * Initialises settings for OAuth integrations.
     *
     * @return void
     */
    final protected function initOAuthSettings(): void {
        $authentication = $this->tokenAuthenticationMethod();
        if (!in_array($authentication, ['client_secret_post', 'client_secret_basic', 'none'], true)) {
            throw new \InvalidArgumentException("Unsupported OAuth client authentication method '{$authentication}'.");
        }

        $this->key('client_id', $this->clientIdLabel, $this->clientIdDescription, true, 'text', [
            'placeholder' => $this->clientIdPlaceholder,
            'default' => $this->clientIdDefault,
            'required' => true,
        ]);
        if ($authentication !== 'none') {
            $this->key('client_secret', $this->clientSecretLabel, $this->clientSecretDescription, true, 'password', [
                'placeholder' => $this->clientSecretPlaceholder,
                'default' => $this->clientSecretDefault,
                'required' => true,
            ]);
        }

        $this->configureSettingsPage();
    }

    /**
     * Returns the URL that receives the OAuth authorization callback.
     *
     * @return string
     */
    final protected function getCallbackUrl(): string {
        return admin_url("admin-post.php?action=meros_integration_oauth_authorisation_callback_{$this->getName()}");
    }

    /**
     * Displays the generated callback URL for registration with the provider.
     *
     * @return void
     */
    private function renderCallbackUrl(): void {
        echo '<p><strong>Return URL:</strong> <code>' . esc_html($this->getCallbackUrl()) . '</code><br>';
        echo '<span class="description">Copy this URL into your application\'s OAuth settings.</span></p>';
    }

    /**
     * Configures the integration's settings page to include a connect button.
     *
     * @return void
     */
    private function configureSettingsPage(): void {
        $page = $this->menuPage;

        $page->hideSettings();
        $page->callback(function (Page $page) {
            if (isset($_GET['status'])) {
                $status = $_GET['status'];
                if ($status === 'exists') {
                    echo '<div class="notice notice-warning is-dismissible "><p>A connection already exists for this integration and environment.</p></div>';
                } elseif ($status === 'error') {
                    $message = $_GET['message'] ?? 'An error occurred during the OAuth process.';
                    echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($message) . '</p></div>';
                } elseif ($status === 'success') {
                    echo '<div class="notice notice-success is-dismissible"><p>Connection to ' . esc_html($this->getLabel()) . ' successful.</p></div>';
                } elseif ($status === 'connection_revoked') {
                    echo '<div class="notice notice-success is-dismissible"><p>Connection revoked successfully.</p></div>';
                } elseif ($status === 'connection_deleted') {
                    echo '<div class="notice notice-success is-dismissible"><p>Connection deleted successfully.</p></div>';
                }
            }
            echo 
                '<nav class="meros-breadcrumbs" aria-label="Breadcrumb">
                    <a href="' . admin_url('admin.php?page=meros-integrations') . '">Integrations</a>
                    <span class="meros-breadcrumb-separator">/ ' . $this->getLabel() . '</span>
                </nav>';

            if (!empty($this->instructions)) {
                echo '<p class="meros-integration-instructions">' . $this->instructions . '</p>';
            }

            $this->renderCallbackUrl();

            echo '<form method="post" action="options.php">';
            settings_fields($page->getOptionGroup());
            do_settings_sections($page->getSlug());

            echo '<div style="display:flex;align-items:center;gap:1rem;margin-top:1rem;">';
            submit_button('Save Changes', 'primary', 'submit', false);
            if ($this->canConnect()) {
                submit_button('Connect', 'primary', 'meros-integration-connect', false, [
                    'data-int-name' => $this->getName(),
                    'data-nonce'    => wp_create_nonce('meros_integration_oauth_start_' . $this->getName())
                ]);
            }
            echo '</div></form>';

            echo $this->getConnectionsRepeater();
        });
    }

    /**
     * Gets the HTML for the connections repeater field shown on the integration setup page.
     *
     * @return string
     */
    private function getConnectionsRepeater(): string {
        $connections = $this->loadConnections();
        if ($connections === null) {
            return '<div class="notice notice-error"><p>OAuth connections are unavailable. Install the framework tables before connecting this integration.</p></div>';
        }

        $heartbeat     = $this->usesRefreshHeartbeat;
        $maxAgeHours   = $this->heartbeatTokenAgeHours;
        $repeaterValue = [];

        foreach ($connections as $connection) {
            $row = [
                'connection_id'             => $connection['id'],
                'connection_integration_id' => $connection['integration_id'],
                'connection_environment'    => $connection['environment'],
                'connection_status'         => $connection['status'] !== 'error' ? $connection['status'] : 'Error: ' . $connection['last_error'],
                'connection_connected_by'   => $connection['user_id'] ? get_userdata($connection['user_id'])->user_login : 'Unknown',
                'connection_connected_at'   => $connection['connected_at'] ? Carbon::parse($connection['connected_at'])->toDateTimeString() : null,
                'connection_revoke_nonce'   => wp_create_nonce('meros_integration_revoke_connection_' . $connection['integration_id'])
            ];

            if ($heartbeat) {
                $issuedAt = $connection['token_issued_at']
                        ? Carbon::parse($connection['token_issued_at'])
                        : null;

                $row['connection_last_renewed_at'] = $issuedAt?->toDateTimeString();

                $row['connection_next_renewal'] = ($issuedAt && $connection['status'] === 'connected')
                        ? $issuedAt->copy()->addHours($maxAgeHours)->toDateTimeString()
                        : 'Not scheduled';
            }

            $repeaterValue[] = $row;
        }

        $repeater = Fields::checkout($this->getProvider())
            ->makeFrom('repeater', function (Repeater $repeater) use ($repeaterValue, $heartbeat) {
                $repeater->name($this->getName() . '_' . $this->getCurrentEnvironment() . '_connections');
                $repeater->label('Current Connections');

                $repeater->allowAdd(false);
                $repeater->allowReorder(false);
                $repeater->removeRowText('Disconnect');
                $repeater->onInit('__meros_integrations_init_connections_repeater');
                $repeater->onRemove('__meros_integrations_revoke_connection');

                $repeater->field('hidden', function ($field) {
                    $field->name('connection_id');
                });

                $repeater->field('hidden', function ($field) {
                    $field->name('connection_integration_id');
                });

                $repeater->field('text', function ($field) {
                    $field->name('connection_status');
                    $field->label('Status');
                    $field->readonly(true);
                });

                $repeater->field('text', function ($field) {
                    $field->name('connection_environment');
                    $field->label('Environment');
                    $field->readonly(true);
                });

                $repeater->field('text', function ($field) {
                    $field->name('connection_connected_by');
                    $field->label('Connected By');
                    $field->readonly(true);
                });

                $repeater->field('text', function ($field) {
                    $field->name('connection_connected_at');
                    $field->label('Connected At');
                    $field->readonly(true);
                });

                $repeater->field('hidden', function ($field) {
                    $field->name('connection_revoke_nonce');
                });

                if ($heartbeat) {
                    $repeater->field('text', function ($field) {
                        $field->name('connection_last_renewed_at');
                        $field->label('Last Renewed');
                        $field->readonly(true);
                    });

                    $repeater->field('text', function ($field) {
                        $field->name('connection_next_renewal');
                        $field->label('Next Renewal');
                        $field->readonly(true);
                    });
                }

                $repeater->default($repeaterValue);
            });

        return $repeater->html();
    }

    // ===================================================================================
    // Attribute Setters
    // ===================================================================================

    /**
     * Sets the integration to use PKCE (Proof Key for Code Exchange)
     *
     * @param bool $use
     *
     * @return void
     */
    final public function usePKCE($use = true): void {
        $this->usesPKCE = $use;
    }

    /**
     * Sets the integration to schedule a heartbeat to keep access tokens valid via the 
     * refersh token flow.
     *
     * @param int|null $tokenAgeInHours
     *
     * @return void
     */
    final public function useRefreshHeartbeat(?int $tokenAgeInHours = null): void {
        $this->usesRefreshHeartbeat = true;

        if ($tokenAgeInHours !== null) {
            $this->heartbeatTokenAgeHours = $tokenAgeInHours;
        }
    }

    // ===================================================================================
    // PKCE Configuration
    // ===================================================================================
    
    /**
     * Returns the transient key for the verifier for an authorization attempt.
     *
     * @param string $state
     * @return string
     */
    private function getPkceTransientKey(string $state): string {
        return 'meros_pkce_' . $this->getName() . '_' . hash('sha256', $state);
    }

    /**
     * Generates and stores a PKCE verifier for an authorization attempt.
     *
     * @param string $state
     * @return string
     */
    private function createPkceCodeVerifier(string $state): string {
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        if (set_transient($this->getPkceTransientKey($state), $verifier, self::AUTHORIZATION_STATE_TTL) !== true) {
            throw new \RuntimeException('Unable to store the OAuth PKCE verifier.');
        }
        return $verifier;
    }

    /**
     * Retrieves and consumes the verifier for a validated authorization attempt.
     *
     * @param string $state
     * @return string
     */
    private function consumePkceCodeVerifier(string $state): string {
        $key = $this->getPkceTransientKey($state);
        $verifier = get_transient($key);
        if (!is_string($verifier) || $verifier === '' || delete_transient($key) !== true) {
            throw new \RuntimeException('The OAuth PKCE verifier is missing or expired.');
        }
        return $verifier;
    }

    // ===================================================================================
    // Authorisation / Initial Token Request Flows
    // ===================================================================================

    /**
     * Returns the integration's authorisation URL.
     * Should be handled by the requester to redirect to the service's authorisation flow.
     *
     * @return string
     */
    final public function startAuthFlow(): string {
        return $this->startAuthFlowForEnvironment($this->getCurrentEnvironment());
    }

    /**
     * Starts OAuth authorization for a specific environment without changing the saved selection.
     *
     * @param string $environment
     *
     * @return string
     */
    final public function startAuthFlowForEnvironment(string $environment): string {
        $this->overrideEnvironment($environment);

        try {
            $state = self::ENVIRONMENT_STATE_PREFIX . bin2hex(random_bytes(32));
            $url = $this->buildAuthorizationUrl($state);
            if ($url !== '') {
                $stored = set_transient($this->environmentStateKey($state), [
                    'environment' => $environment,
                    'user_id' => get_current_user_id(),
                ], self::AUTHORIZATION_STATE_TTL);
                if ($stored !== true) {
                    throw new \RuntimeException('Unable to store the OAuth authorization state.');
                }
            }

            return $url;
        } finally {
            $this->clearEnvironmentOverride();
        }
    }

    /**
     * Builds the full authorization URL with the given state.
     *
     * @param string $state
     *
     * @return string
     */
    private function buildAuthorizationUrl(string $state): string {
        if ($this->canConnect() === false) {
            return '';
        }

        $params = $this->getAuthorizationParams();
        $params['state'] = $state;

        // Append PKCE params if enabled
        if ($this->usesPKCE || $this->tokenAuthenticationMethod() === 'none') {
            $verifier = $this->createPkceCodeVerifier($state);
            $params['code_challenge']        = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            $params['code_challenge_method'] = 'S256';
        }

        return $this->buildRequestUrl(
            $this->getAuthorizationUrl(),
            $params
        );
    }

    /**
     * Returns the provider's authorization endpoint.
     *
     * @return string
     */
    abstract protected function getAuthorizationUrl(): string;

    /**
     * Returns the standard authorization request parameters.
     *
     * @return array
     */
    protected function getAuthorizationParams(): array {
        $params = [
            'client_id'     => '{client_id}',
            'redirect_uri'  => $this->getCallbackUrl(),
            'response_type' => 'code'
        ];

        $scopes = $this->authorizationScopes();
        if ($scopes !== []) {
            $params['scope'] = implode(' ', $scopes);
        }

        return $params;
    }

    /**
     * Returns the OAuth scopes requested during authorization.
     *
     * @return array<string>
     */
    protected function authorizationScopes(): array {
        return [];
    }

    /**
     * Handles the integration's authorisation callback.
     *
     * @return void
     */
    private function authorise(): void {
        if (!current_user_can('manage_options')) {
            wp_die("You don't have permission to carry out this operation");
        }

        $params = Context::params();
        $environment = $this->resolveAuthorizationEnvironment($params);
        $this->overrideEnvironment($environment);

        $error  = $this->getAuthorizationError($params);

        if (is_string($error)) {
            $this->logOauthError($error);
            $this->redirect('error', $error);
        }

        if (is_array($error) && !empty($error)) {
            $code = isset($error[2]) && is_numeric($error[2]) ? (int) $error[2] : null;
            $this->logOauthError($error[0], $error[1] ?? '', $code);
            $this->redirect('error', $error[0]);
        }

        $code = $this->getAuthorizationCode($params);

        if ($code === null) {
            $error = 'Authorization code not found in authorization response.';
            $this->logOauthError($error);
            $this->redirect('error', $error);
        }

        // Exchange the authorisation code for an access token
        $response = $this->exchangeCodeForToken($code, $params['state']);

        // Store the token response 
        $this->storeToken($response);

        // Redirect to a success page or back to the integration settings
        $this->redirect('success');
    }

    /**
     * Resolves the environment for the authorization attempt based on the provided parameters.
     *
     * @param array $params
     *
     * @return string
     */
    private function resolveAuthorizationEnvironment(array $params): string {
        $state = $params['state'] ?? null;
        if (!is_string($state) || !str_starts_with($state, self::ENVIRONMENT_STATE_PREFIX)) {
            $error = 'The integration authorization state is missing or invalid.';
            $this->logOauthError($error);
            $this->redirect('error', $error);
        }

        $key = $this->environmentStateKey($state);
        $attempt = get_transient($key);

        if (
            !is_array($attempt)
            || ($attempt['user_id'] ?? null) !== get_current_user_id()
            || !is_string($attempt['environment'] ?? null)
            || !array_key_exists($attempt['environment'], $this->getEnvironments())
        ) {
            $error = 'The integration authorization state is invalid or expired.';
            $this->logOauthError($error);
            $this->redirect('error', $error);
        }

        if (delete_transient($key) !== true) {
            $error = 'Unable to clear the OAuth authorization state.';
            $this->logOauthError($error);
            $this->redirect('error', $error);
        }

        return $attempt['environment'];
    }

    /**
     * Returns the transient key used to store the environment state for the given authorization state.
     *
     * @param string $state
     *
     * @return string
     */
    private function environmentStateKey(string $state): string {
        return 'meros_oauth_environment_' . $this->getName() . '_' . hash('sha256', $state);
    }

    /**
     * Returns the authorization code provided by the connected application as part of the authorization flow.
     * In most cases, this method needs to be overidden by implementing classes to return the correct parameter from
     * the authorization response.
     *
     * @param array $authorizationResponse
     *
     * @return string|null
     */
    protected function getAuthorizationCode(array $authorizationResponse): ?string {
        if (!is_string($authorizationResponse['code'] ?? null)) {
            return null;
        }

        return $authorizationResponse['code'];
    }

    /**
     * Looks for and returns an authorization error based on the given response provided by the connected application as part of the authorization flow.
     * In most cases, this method needs to be overidden by implementing classes to scan and return an error based on the structure of the response.
     * 
     * Implementing classes may also overide the $authorizationKeys property of this contract if their application returns multiple error-related parameters.
     * This method will use them to construct an array which is then used to log an integration error and redirect the user back to the integration's settings page.
     *
     * @param array $authorizationResponse
     *
     * @return string|array|null
     */
    protected function getAuthorizationError(array $authorizationResponse): string|array|null {
        $error = [];

        foreach ($this->authorizationErrorKeys as $key) {
            if (is_string($authorizationResponse[$key] ?? null)) {
                $error[] = $authorizationResponse[$key];
            }
        }

        if (count($error) > 1) {
            return $error;
        }

        if (count($error) === 1) {
            return reset($error);
        }

        return null;
    }

    /**
     * Exchanges an authorisation code passed from the authorisation callback for an access token.
     *
     * @param string $code
     * @param string $state
     *
     * @return array
     */
    private function exchangeCodeForToken(string $code, string $state): array {
        // Get the token endpoint url
        $endpoint = $this->buildRequestUrl($this->getTokenRequestEndpoint());

        // Get the headers for the request
        $headers = $this->getTokenRequestHeaders();

        // Get the method
        $method = $this->getTokenRequestMethod();
        if (!in_array($method, ['POST', 'GET'])) {
            $error = 'Invalid HTTP method for token request';
            $this->logOauthError($error);
            $this->redirect('error', $error);
        }

        // Build overrides — include PKCE verifier if enabled
        $overrides = ['code' => $code];

        if ($this->usesPKCE || $this->tokenAuthenticationMethod() === 'none') {
            try {
                $overrides['code_verifier'] = $this->consumePkceCodeVerifier($state);
            } catch (\RuntimeException $exception) {
                $this->logOauthError($exception->getMessage());
                $this->redirect('error', $exception->getMessage());
            }
        }

        // Build the request payload
        $payload = $this->buildRequestPayload($this->getTokenRequestPayload(), $overrides);
        $this->applyTokenClientAuthentication($headers, $payload);

        $response = $this->httpClient->send([
            'method'  => $method,
            'url'     => $endpoint,
            'headers' => $headers,
            'payload' => $payload,
            'format'  => $this->validateTokenRequestFormat($this->getTokenRequestFormat())
        ]);

        if (!$response->successful()) {
            $error = 'Failed to exchange authorization code for token. HTTP Status: ' . $response->status();
            $this->logOauthError($error);
            $this->redirect('error', $error);
        }

        $formatted = $this->formatResponseBody($response->body(), $this->getTokenResponseFormat());
        return $this->parseTokenResponse($formatted);
    }

    /**
     * Returns the provider's token endpoint.
     *
     * @return string
     */
    abstract protected function getTokenRequestEndpoint(): string;

    /**
     * Returns the HTTP method used to request a token. This method should return either 'POST' or 'GET'.
     *
     * @return string
     */
    protected function getTokenRequestMethod(): string {
        return 'POST';
    }

    /**
     * Returns an array of headers to be sent as part of the token request.
     *
     * @return array
     */
    protected function getTokenRequestHeaders(): array {
        return [
            'Accept'       => 'application/json',
            'Content-Type' => $this->getTokenRequestFormat() === 'json'
                ? 'application/json'
                : 'application/x-www-form-urlencoded'
        ];
    }

    /**
     * Returns the token endpoint's client authentication method.
     *
     * @return string One of client_secret_post, client_secret_basic, or none.
     */
    protected function tokenAuthenticationMethod(): string {
        return 'client_secret_post';
    }

    /**
     * Returns the token request body format.
     *
     * @return string Either form or json.
     */
    protected function getTokenRequestFormat(): string {
        return 'form';
    }

    /**
     * Validates the token request encoding.
     *
     * @param string $format
     *
     * @return string
     */
    private function validateTokenRequestFormat(string $format): string {
        if (!in_array($format, ['form', 'json'], true)) {
            throw new \InvalidArgumentException("Unsupported OAuth token request format '{$format}'.");
        }
        return $format;
    }

    /**
     * Applies the configured OAuth client authentication to a token request.
     *
     * @param array $headers
     * @param array $payload
     *
     * @return void
     */
    private function applyTokenClientAuthentication(array &$headers, array &$payload): void {
        $method = $this->tokenAuthenticationMethod();
        if ($method === 'client_secret_basic') {
            $id = $this->settings('client_id', true);
            $secret = $this->settings('client_secret', true);
            if (!is_string($id) || $id === '' || !is_string($secret) || $secret === '') {
                throw new \RuntimeException('OAuth client ID and secret are required for client_secret_basic.');
            }
            $headers['Authorization'] = 'Basic ' . base64_encode(urlencode($id) . ':' . urlencode($secret));
            unset($payload['client_id'], $payload['client_secret']);
        } elseif ($method === 'none') {
            unset($payload['client_secret']);
        } elseif ($method !== 'client_secret_post') {
            throw new \InvalidArgumentException("Unsupported OAuth client authentication method '{$method}'.");
        }
    }

    /**
     * Returns the expected format of a token request response.
     *
     * @return string
     */
    protected function getTokenResponseFormat(): string {
        return 'json';
    }

    /**
     * Returns the payload to be sent with a token request. In most cases, this method needs to be overidden
     * by implementing classes to provide the necessary key => value pairs to be sent with the request.
     *
     * @return array
     */
    protected function getTokenRequestPayload(): array {
        $payload = [
            'grant_type'   => 'authorization_code',
            'redirect_uri' => $this->getCallbackUrl(),
            'client_id'    => '{client_id}',
        ];

        if ($this->tokenAuthenticationMethod() === 'client_secret_post') {
            $payload['client_secret'] = '{client_secret}';
        }

        return $payload;
    }

    /**
     * Parses a token request repsonse and returns the sanitized array for storage in the External Connections table.
     * This method must return an access token keyed by 'access_token' in the array.
     *
     * @param array $response
     *
     * @return array
     */
    protected function parseTokenResponse(array $response): array {
        $issuedAt = $response['issued_at'] ?? null;
        $expiresAt = $response['expires_at'] ?? null;
        if ($expiresAt === null && isset($response['expires_in']) && is_numeric($response['expires_in']) && (int) $response['expires_in'] > 0) {
            $issuedAt = $issuedAt ?? time();
            $issuedTimestamp = $this->resolveTimestamp($issuedAt);
            if ($issuedTimestamp !== null) {
                $expiresAt = $issuedTimestamp->copy()->addSeconds((int) $response['expires_in'])->getTimestamp();
            }
        }

        return [
            'access_token'  => $response['access_token'] ?? null,
            'id_token'      => $response['id_token'] ?? null,
            'refresh_token' => $response['refresh_token'] ?? null,
            'issued_at'     => $issuedAt,
            'expires_at'    => $expiresAt,
            'scope'         => $response['scope'] ?? null
        ];
    }

    /**
     * Stores a token response, and other relevant integration data, as an entry in the
     * External Connections table.
     *
     * @param array  $response
     *
     * @return void
     */
    private function storeToken(array $response): void {
        $accessToken  = $response['access_token'] ?? null;
        $idToken      = $response['id_token'] ?? null;
        $refreshToken = $response['refresh_token'] ?? null;
        $issuedAt     = $response['issued_at'] ?? null;
        $expiresAt    = $response['expires_at'] ?? null;
        $scopes       = $response['scope'] ?? null;

        if ($accessToken !== null) {
            ExternalConnection::updateOrCreate(
                [
                    'integration_id' => $this->getName(),
                    'environment'    => $this->getCurrentEnvironment(),
                ],
                [
                    'user_id'          => get_current_user_id(),
                    'label'            => $this->getLabel() . ' ' . now()->format('Y-m-d H:i:s'),
                    'is_active'        => true,
                    'access_token'     => $accessToken,
                    'refresh_token'    => $refreshToken,
                    'id_token'         => $idToken,
                    'scopes'           => $scopes,
                    'token_issued_at'  => $this->resolveTimestamp($issuedAt),
                    'token_expires_at' => $this->resolveTimestamp($expiresAt),
                    'last_used_at'     => now(),
                    'connected_at'     => $this->getConnection()['connected_at'] ?? now(), // preserve original connected_at if updating
                    'status'           => 'connected',
                    'status_reason'    => 'Successfully connected via OAuth.',
                    'metadata'         => array_filter($response, function ($key) {
                        return !in_array($key, [
                            'access_token',
                            'refresh_token',
                            'id_token',
                            'scope',
                            'issued_at',
                            'expires_at',
                        ], true);
                    }, ARRAY_FILTER_USE_KEY),
                ]
            );
        } else {
            $error = 'Access token not found in the token response.';
            $this->logOauthError($error);
            $this->redirect('error', $error);
        }
    }

    // ===================================================================================
    // Token Refresh Flow
    // ===================================================================================

    /**
     * Retrieves the refresh token from the current connection if it exists.
     *
     * @return string|null
     */
    protected function getRefreshToken(): ?string {
        $connection = $this->getConnection();
        if (is_array($connection) && isset($connection['refresh_token'])) {
            return $connection['refresh_token'];
        }

        return null;
    }

    /**
     * Determines whether the access token should be refreshed based on the provided error.
     *
     * @param string $errorTitle
     * @param string $errorMessage
     * @param int|null $errorCode
     *
     * @return boolean
     */
    protected function shouldRefreshToken(string $errorTitle, string $errorMessage = '', ?int $errorCode = null): bool {
        // Should be implemented by the specific integration if token refresh is supported.
        return false;
    }

    /**
     * Attempts to refresh the integration's access token using the current connection's refresh token if it exists.
     *
     * @param string|null $failedAccessToken Access token rejected by the provider, if applicable.
     * @return string|null
     */
    protected function refreshToken(?string $failedAccessToken = null): ?string {
        $observed = $this->getConnection();
        if (!is_array($observed) || !isset($observed['id'])) {
            $this->logOauthError('Cannot refresh access token: no connection is stored.');
            return null;
        }

        $database = (new ExternalConnection())->getConnection();
        return $database->transaction(function () use ($observed, $failedAccessToken): ?string {
            $model = ExternalConnection::whereKey($observed['id'])->lockForUpdate()->first();
            if (!$model || $model->status !== 'connected' || !$model->is_active) {
                $this->logOauthError('Cannot refresh access token: the connection is no longer active.');
                return null;
            }

            $connection = $model->toArray();
            $previousToken = $failedAccessToken ?? ($observed['access_token'] ?? null);
            if ($previousToken !== null && $connection['access_token'] !== $previousToken) {
                return $connection['access_token'];
            }

            return $this->refreshLockedConnection($connection);
        });
    }

    /**
     * Refreshes a connection while its database row is locked.
     *
     * @param array $connection
     * @return string|null
     */
    private function refreshLockedConnection(array $connection): ?string {
        $refreshToken = $connection['refresh_token'] ?? null;

        if (!is_string($refreshToken) || $refreshToken === '') {
            $this->logOauthError('Cannot refresh access token: no refresh token is stored for this connection.');
            return null;
        }

        // Get the refresh token endpoint url
        $endpoint = $this->buildRequestUrl($this->getRefreshTokenEndpoint());

        // Get the headers for the request
        $headers = $this->getRefreshTokenRequestHeaders();

        // Get the method
        $method = $this->getRefreshTokenRequestMethod();
        if (!in_array($method, ['POST', 'GET'])) {
            $error = 'Invalid HTTP method for refresh token request';
            $this->logOauthError($error);
            return null;
        }

        // Build the request payload. The refresh token comes from the connection
        // record rather than a configurable setting, so it is passed as an override.
        $payload = $this->buildRequestPayload($this->getRefreshTokenRequestPayload(), [
            'refresh_token' => $refreshToken
        ]);
        $this->applyTokenClientAuthentication($headers, $payload);

        $response = $this->httpClient->send([
            'method'  => $method,
            'url'     => $endpoint,
            'headers' => $headers,
            'payload' => $payload,
            'format'  => $this->validateTokenRequestFormat($this->getRefreshTokenRequestFormat())
        ]);

        if (!$response->successful()) {
            $body = $this->formatResponseBody($response->body(), $this->getRefreshTokenResponseFormat());
            $tokenIsExpired = $this->refreshTokenIsExpired($body);

            if ($tokenIsExpired) {
                $this->logOauthError('Refresh token is no longer valid: ' . ($body['error_description'] ?? 'unknown reason'));
                $this->updateConnection($connection['id'], [
                    'status'        => 'expired',
                    'status_reason' => 'Re-authorization required (' . ($body['error_description'] ?? 'refresh token expired') . ')',
                ]);
                return null;
            }

            $error = 'Failed to refresh access token. HTTP Status: ' . $response->status();
            $this->logOauthError($error);
            return null;
        }

        $formatted = $this->formatResponseBody($response->body(), $this->getRefreshTokenResponseFormat());
        $parsed    = $this->parseRefreshTokenResponse($formatted, $refreshToken);

        if (($parsed['access_token'] ?? null) === null) {
            $this->logOauthError('Access token not found in the refresh token response.');
            return null;
        }

        // Persist the refreshed token onto the existing connection.
        $this->updateConnection($connection['id'], [
            'access_token'      => $parsed['access_token'],
            'id_token'          => $parsed['id_token'] ?? null,
            'refresh_token'     => $parsed['refresh_token'],
            'token_issued_at'   => $this->resolveTimestamp($parsed['issued_at'] ?? null),
            'token_expires_at'  => $this->resolveTimestamp($parsed['expires_at'] ?? null),
            'last_used_at'      => now(),
            'last_refreshed_at' => now(),
            'status'            => 'connected',
            'status_reason'     => 'Access token refreshed successfully.'
        ]);

        return $parsed['access_token'];
    }

    /**
     * Returns the application's refresh token request endpoint. In most cases, this method needs to be
     * overidden by implementing classes to provide the absolute URL needed to request a refresh token from their application.
     *
     * @return string
     */
    protected function getRefreshTokenEndpoint(): string {
        return $this->getTokenRequestEndpoint();
    }

    /**
     * Returns the HTTP method used to request a new token. This method should return either 'POST' or 'GET'.
     *
     * @return string
     */
    protected function getRefreshTokenRequestMethod(): string {
        return $this->getTokenRequestMethod();
    }

    /**
     * Returns the refresh token request body format.
     *
     * @return string Either form or json.
     */
    protected function getRefreshTokenRequestFormat(): string {
        return $this->getTokenRequestFormat();
    }

    /**
     * Returns the expected format of a (refresh) token request response.
     *
     * @return string
     */
    protected function getRefreshTokenResponseFormat(): string {
        return $this->getTokenResponseFormat();
    }

    /**
     * Returns an array of headers to be sent as part of the refresh token request.
     *
     * @return array
     */
    protected function getRefreshTokenRequestHeaders(): array {
        $headers = $this->getTokenRequestHeaders();
        $defaultTokenContentType = $this->getTokenRequestFormat() === 'json'
            ? 'application/json'
            : 'application/x-www-form-urlencoded';
        if (($headers['Content-Type'] ?? null) === $defaultTokenContentType) {
            $headers['Content-Type'] = $this->getRefreshTokenRequestFormat() === 'json'
                ? 'application/json'
                : 'application/x-www-form-urlencoded';
        }
        return $headers;
    }

    /**
     * Returns the payload to be sent with a refresh token request. In most cases, this method needs to be overidden
     * by implementing classes to provide the necessary key => value pairs to be sent with the request.
     *
     * @return array
     */
    protected function getRefreshTokenRequestPayload(): array {
        $payload = [
            'grant_type' => 'refresh_token',
            'client_id' => '{client_id}',
        ];

        if ($this->tokenAuthenticationMethod() === 'client_secret_post') {
            $payload['client_secret'] = '{client_secret}';
        }

        return $payload;
    }

    /**
     * Parses a refresh token request repsonse.
     * This method must return an refresh token keyed by 'refresh_token' in the array.
     *
     * @param array $response
     *
     * @return array
     */
    protected function parseRefreshTokenResponse(array $response, string $currentRefreshToken): array {
        $parsed = $this->parseTokenResponse($response);

        if ($parsed['refresh_token'] === null) {
            $parsed['refresh_token'] = $currentRefreshToken;
        }

        return $parsed;
    }

    /**
     * Returns whether a refresh token has expired based on the refresh token response body.
     *
     * @param array $responseBody
     *
     * @return boolean
     */
    protected function refreshTokenIsExpired(array $responseBody): bool {
        return ($responseBody['error'] ?? '') === 'invalid_grant';
    }

    /**
     * Initialises a heartbeat to keep refresh tokens valid, if opted-into by implementing
     * classes.
     *
     * @return void
     */
    final protected function initHeartbeat(): void {
        $enabled = $this->usesRefreshHeartbeat;
        if ($enabled === false) return;

        $hook = "meros_integration_heartbeat_{$this->getName()}";

        add_action($hook, function (int $maxAge = 0) {
            $connection = $this->getConnection();
            if (!is_array($connection) || $connection['is_active'] === false) {
                return;
            }

            if ($connection['status'] !== 'connected') {
                return;
            }

            // Prefer the arg the event was scheduled with, falling back to the
            // current method value for robustness (e.g. manually fired via do_action).
            $maxAge = $maxAge > 0 ? $maxAge : $this->heartbeatTokenAgeHours;
            $issuedAt = $connection['token_issued_at'] ? Carbon::parse($connection['token_issued_at']) : null;

            if ($issuedAt === null || $issuedAt->diffInHours(now()) >= $maxAge) {
                $this->refreshToken($connection['access_token'] ?? null);
            }
        });

        add_action('init', function () use ($hook) {
            $maxAge = $this->heartbeatTokenAgeHours;

            // Sweep any events for this hook carrying a stale max-age arg.
            $crons = (array) get_option('cron', []);

            foreach ($crons as $timestamp => $hooks) {
                if (!isset($hooks[$hook])) {
                    continue;
                }

                foreach ($hooks[$hook] as $signature => $event) {
                    if (($event['args'][0] ?? null) !== $maxAge) {
                        wp_unschedule_event((int) $timestamp, $hook, $event['args']);
                    }
                }
            }

            // Schedule with the current value if not already present.
            if (wp_next_scheduled($hook, [$maxAge]) === false) {
                wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', $hook, [$maxAge]);
            }
        });
    }

    // ===================================================================================
    // Request Building
    // ===================================================================================

    /**
     * Retrieves the access token from the current connection if it exists.
     *
     * @return string|null
     */
    protected function getAccessToken(): ?string {
        $connection = $this->getConnection();
        if (is_array($connection) && isset($connection['access_token'])) {
            return $connection['access_token'];
        }

        return null;
    }

    /**
     * Builds a request url with the provided endpoint and optional additional query parameters.
     *
     * @param string $endpoint
     * @param array  $queryParams
     *
     * @return string
     */
    final protected function buildRequestUrl(string $endpoint, array $queryParams = []): string {
        if (Str::contains($endpoint, '{')) {
            $segments = explode('/', $endpoint);
            $segments = array_map(function ($segment) {
                if (Str::startsWith($segment, '{') && Str::endsWith($segment, '}')) {
                    $varName = trim($segment, '{}');
                    return $this->settings($varName);
                }
                return $segment;
            }, $segments);

            $endpoint = implode('/', $segments);
        }

        if (!empty($queryParams)) {

            foreach ($queryParams as $key => $value) {
                $queryParams[$key] = $this->sanitizeDynamicValue(
                    $this->resolveDynamicValue($value)
                );
            }

            $parts = explode('#', $endpoint, 2);
            $separator = str_contains($parts[0], '?') ? (str_ends_with($parts[0], '?') || str_ends_with($parts[0], '&') ? '' : '&') : '?';
            $endpoint = $parts[0] . $separator . http_build_query($queryParams);
            if (isset($parts[1])) {
                $endpoint .= '#' . $parts[1];
            }
        }

        return $endpoint;
    }

    /**
     * Builds a request payload with the provided schema and any additional override values.
     *
     * @param array $schema
     * @param array $overrides
     *
     * @return array
     */
    private function buildRequestPayload(array $schema, array $overrides = []): array {
        $payload = [];

        foreach ($schema as $key => $value) {
            if (isset($overrides[$key])) {
                $payload[$key] = $overrides[$key];
            } else {
                $payload[$key] = $this->sanitizeDynamicValue(
                    $this->resolveDynamicValue($value)
                );
            }
        }

        return array_merge($payload, $overrides);
    }

    /**
     * Resolves a dynamic value by checking if it is a string that starts and ends with curly braces, indicating that it is a variable. 
     * If it is, the method retrieves the corresponding setting value for that variable.
     *
     * @param mixed $value The value to resolve.
     *
     * @return mixed The resolved value, or the original value if it is not a dynamic variable.
     */
    private function resolveDynamicValue(mixed $value): mixed {
        if (is_string($value) && Str::startsWith($value, '{') && Str::endsWith($value, '}')) {
            $varName = trim($value, '{}');
            return $this->settings($varName, true);
        }

        return $value;
    }

    /**
     * Sanitises a dynamic value by converting it to a string representation.
     *
     * @param mixed $value The value to sanitize.
     *
     * @return string The sanitized string representation of the value.
     */
    private function sanitizeDynamicValue(mixed $value): string {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return '';
        }

        if (is_array($value) || is_object($value)) {
            return json_encode($value);
        }

        return (string) $value;
    }

    // ===================================================================================
    // Helpers
    // ===================================================================================

    /**
     * Logs an OAuth error without changing an existing connection's status.
     *
     * @param string       $title
     * @param string       $message
     * @param integer|null $code
     *
     * @return void
     */
    private function logOauthError(string $title, string $message = '', ?int $code = null): void {
        $this->logError($title, $message, $code);

    }

    /**
     * Parses a HTTP request response body and returns it as an array.
     *
     * @param string $body
     * @param string $format
     *
     * @return array
     */
    protected function formatResponseBody(string $body, string $format): array {
        if ($body === '') {
            return [];
        }

        if ($format === 'form') {
            parse_str($body, $parsed);
            return is_array($parsed) ? $parsed : [];
        }

        $parsed = json_decode($body, true);

        return is_array($parsed) ? $parsed : [];
    }

    /**
     * Resolves a timestamp into a value compatible with Laravel timestamp columns.
     *
     * Supports Unix seconds, Unix milliseconds, and date strings.
     */
    private function resolveTimestamp(mixed $value): ?Carbon {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (is_numeric($value)) {
                $timestamp = (int) $value;

                // 13-digit values are typically Unix milliseconds.
                if (abs($timestamp) >= 100000000000) {
                    return Carbon::createFromTimestampMs($timestamp, 'UTC');
                }

                return Carbon::createFromTimestamp($timestamp, 'UTC');
            }

            return Carbon::parse((string) $value, 'UTC');
        } catch (\Throwable $exception) {
            $this->logError('Unable to parse OAuth token timestamp.', $exception->getMessage());
            return null;
        }
    }

    /**
     * Helper for redirecting post-Oauth events.
     *
     * @param string $status
     * @param string $message
     *
     * @return void
     */
    private function redirect(string $status, string $message = '') {
        $params = '&status=' . $status;
        if ($message !== '') {
            $params .= '&message=' . urlencode($message);
        }

        wp_redirect(admin_url('options-general.php?page=meros-integrations&integration=' . $this->getName('slug') . $params));
        exit;
    }

    /**
     * Determines whether an administrator can connect using the saved settings.
     *
     * @return boolean
     */
    private function canConnect(): bool {
        if (!current_user_can('manage_options')) {
            return false;
        }

        $environment = $this->getCurrentEnvironment();
        foreach ($this->settings()->getItems() as $setting) {
            $name = $setting->getName();
            if ($this->settingEnvironment($name) !== $environment) {
                continue;
            }
            if (!$setting->getField()?->isRequired()) {
                continue;
            }
            $value = $this->settings()->getItemValue($name, true);
            if ($value === null || (is_string($value) && trim($value) === '') || (is_array($value) && $value === [])) {
                return false;
            }
        }

        $connections = $this->loadConnections();
        return $connections !== null && collect($connections)->where('status', 'connected')->isEmpty();
    }

    /**
     * Returns the current site-wide connection, preferring a connected record.
     *
     * @return array|null
     */
    protected function getConnection(): ?array {
        $this->getCurrentEnvironment(true);
        $connections = $this->loadConnections();
        if ($connections === null) {
            return null;
        }

        $connections = collect($connections);
        return $connections->firstWhere('status', 'connected') ?? $connections->first();
    }

    /**
     * Marks this integration's connection in the given environment as revoked.
     *
     * @return int The number of connections revoked.
     */
    final public function revokeToken(?string $environment = null): int {
        $connections = $this->connectionsForEnvironment($environment);
        $count = 0;

        foreach ($connections as $connection) {
            $connection->is_active = false;
            $connection->status = 'revoked';
            $connection->status_reason = 'Revoked via WP-CLI.';
            $connection->revoked_at = now();
            $connection->save();
            $count++;
        }

        return $count;
    }

    /**
     * Deletes this integration's connection in the given environment.
     *
     * @return int The number of connections deleted.
     */
    final public function deleteToken(?string $environment = null): int {
        $connections = $this->connectionsForEnvironment($environment);
        $count = 0;

        foreach ($connections as $connection) {
            $connection->delete();
            $count++;
        }

        return $count;
    }

    private function connectionsForEnvironment(?string $environment): EloquentCollection {
        $environment ??= $this->getCurrentEnvironment();
        if (!array_key_exists($environment, $this->getEnvironments())) {
            throw new \InvalidArgumentException("Unknown environment '{$environment}' for integration '{$this->getName()}'.");
        }

        $query = ExternalConnection::where('integration_id', $this->getName())
            ->where('environment', $environment);

        return $query->get();
    }

    /**
     * Determines whether there is an active connection for this integration.
     * 
     * @param bool $checkEnabled Whether to check if the integration is enabled before determining active connection. Defaults to true.
     *
     * @return bool
     */
    final public function hasActiveConnection(bool $checkEnabled = true): bool {
        $enabled = $this->isEnabled();

        if ($checkEnabled && !$enabled) {
            return false;
        }

        $connection = $this->getConnection();
        return $connection !== null && isset($connection['status']) && $connection['status'] === 'connected';
    }

    /**
     * Checks whether the current OAuth connection has an access token.
     *
     * @return bool
     */
    final protected function isOAuthReady(): bool {
        if (!$this->hasActiveConnection()) {
            return false;
        }

        $token = $this->getAccessToken();
        return is_string($token) && trim($token) !== '';
    }

    /**
     * Updates a connection model with the given id.
     *
     * @param integer $id
     * @param array   $data
     *
     * @return void
     */
    protected function updateConnection(int $id, array $data): void {
        $connection = ExternalConnection::find($id);

        if (!($connection instanceof ExternalConnection)) {
            return;
        }
        
        foreach ($data as $key => $value) {
            $connection->{$key} = $value;
        }

        $connection->save();
    }
}