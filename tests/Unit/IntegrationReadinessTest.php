<?php

namespace MM\Meros\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use MM\Meros\Contracts\Register;
use MM\Meros\Contracts\Features\Integrations\Integration as IntegrationContract;
use MM\Meros\Registers\Integrations;
use MM\Meros\Support\Registers as RegistersRegistry;
use MM\Meros\Tests\Support\ReadinessOAuth;
use MM\Meros\Tests\Support\ReadinessSettings;
use MM\Meros\Tests\Support\SwitchTestSettings;
use MM\Meros\Tests\Support\PublicReadinessOAuth;
use MM\Meros\Tests\Support\BasicReadinessOAuth;
use MM\Meros\Tests\Support\JsonReadinessOAuth;
use MM\Meros\Tests\Support\JsonRefreshReadinessOAuth;
use MM\Meros\Tests\Support\ReadinessHttpClient;
use MM\Meros\Contracts\Features\Admin\Setting;
use MM\Meros\Contracts\Features\Admin\Page;
use MM\Meros\Contracts\Features\Data\DataItem;
use MM\Meros\Contracts\Features\Data\TableCreator;
use MM\Meros\App\Components\Fields\Text;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Tests integration readiness refreshes and resolution through identifiers, classes and facades.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class IntegrationReadinessTest extends TestCase {
    private Connection $database;
    private ReadinessSettings $settings;
    private ReadinessOAuth $integration;

    protected function setUp(): void {
        require_once dirname(__DIR__) . '/Support/IntegrationReadiness.php';
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $this->database = $capsule->getConnection();
        $this->database->statement('CREATE TABLE meros_external_connections (id INTEGER PRIMARY KEY, label TEXT, integration_id TEXT, environment TEXT, user_id INTEGER, status TEXT, access_token TEXT, refresh_token TEXT, id_token TEXT, scopes TEXT, metadata TEXT, token_issued_at DATETIME, token_expires_at DATETIME, last_used_at DATETIME, connected_at DATETIME, last_refreshed_at DATETIME, is_active INTEGER, status_reason TEXT, revoked_at DATETIME, created_at DATETIME, updated_at DATETIME)');
        $encrypter = new Encrypter(str_repeat('a', 32), 'AES-256-CBC');
        Model::encryptUsing($encrypter);
        $this->settings = (new ReflectionClass(ReadinessSettings::class))->newInstanceWithoutConstructor();
        $this->settings->initialiseForTest('readiness_options');
        $this->integration = (new ReflectionClass(ReadinessOAuth::class))->newInstanceWithoutConstructor();
        $this->integration->initialiseForTest('provider_readiness', $this->settings);
        $GLOBALS['options']['readiness_options'] = [
            'provider_readiness_enabled' => true,
            'provider_readiness_current_environment' => 'sandbox',
            'client_id_production' => 'test-client',
            'client_secret_production' => 'test-secret',
            'client_id_sandbox' => 'client +id',
            'client_secret_sandbox' => 'sec:ret /?',
        ];
        $GLOBALS['userId'] = 1;
        $this->database->table('meros_external_connections')->insert([
            ['integration_id' => 'provider_readiness', 'environment' => 'sandbox', 'user_id' => 1, 'status' => 'connected', 'access_token' => $encrypter->encryptString('sandbox-token')],
            ['integration_id' => 'provider_readiness', 'environment' => 'production', 'user_id' => 2, 'status' => 'connected', 'access_token' => $encrypter->encryptString('production-token')],
        ]);
    }

    public function testReadinessRefreshesSettingsUserEnvironmentAndConnection(): void {
        self::assertTrue($this->integration->ready());
        $GLOBALS['options']['readiness_options']['provider_readiness_enabled'] = false;
        self::assertFalse($this->integration->ready());
        $GLOBALS['options']['readiness_options']['provider_readiness_enabled'] = true;
        $GLOBALS['userId'] = 2;
        self::assertTrue($this->integration->ready());
        $GLOBALS['options']['readiness_options']['provider_readiness_current_environment'] = 'production';
        self::assertTrue($this->integration->ready());
        $this->database->table('meros_external_connections')->where('environment', 'production')->update(['status' => 'revoked']);
        self::assertFalse($this->integration->ready());
        $this->database->table('meros_external_connections')->where('environment', 'production')->update(['status' => 'connected', 'access_token' => null]);
        self::assertFalse($this->integration->ready());
    }

    public function testOAuthBootDefersConnectionsAndRecoversAfterTableInstallation(): void {
        $schema = $this->database->getSchemaBuilder();
        $schema->drop('meros_external_connections');
        $page = (new ReflectionClass(Page::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(IntegrationContract::class, 'menuPage'))->setValue($this->integration, $page);
        $this->database->enableQueryLog();
        $this->database->flushQueryLog();

        (new ReflectionMethod(ReadinessOAuth::class, 'initOAuth'))->invoke($this->integration);
        (new ReflectionMethod(ReadinessOAuth::class, 'configureSettingsPage'))->invoke($this->integration);
        self::assertSame([], $this->database->getQueryLog());
        self::assertArrayHasKey('wp_ajax_meros_integration_oauth_start_provider_readiness', $GLOBALS['integrationActions']);

        self::assertFalse($this->integration->ready());
        self::assertSame('OAuth connection table missing', $this->integration->errors[0][0]);
        self::assertFalse((new ReflectionMethod(ReadinessOAuth::class, 'canConnect'))->invoke($this->integration));
        self::assertSame('', $this->integration->startAuthFlow());
        self::assertStringContainsString(
            'Install the framework tables',
            (new ReflectionMethod(ReadinessOAuth::class, 'getConnectionsRepeater'))->invoke($this->integration)
        );

        $creator = require dirname(__DIR__, 2) . '/src/database/tables/003_meros_external_connections/create_meros_external_connections_table.php';
        $creator->__init();
        $definition = (new ReflectionProperty(TableCreator::class, 'definition'))->getValue($creator);
        $schema->create('meros_external_connections', $definition->callback);
        self::assertTrue((new ReflectionMethod(ReadinessOAuth::class, 'canConnect'))->invoke($this->integration));
        $this->database->table('meros_external_connections')->insert([
            'label' => 'sandbox connection',
            'integration_id' => 'provider_readiness',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => (new Encrypter(str_repeat('a', 32), 'AES-256-CBC'))->encryptString('token'),
        ]);
        self::assertTrue($this->integration->ready());
        self::assertFalse((new ReflectionMethod(ReadinessOAuth::class, 'canConnect'))->invoke($this->integration));
    }

    public function testOAuthReadinessSurfacesOtherDatabaseErrors(): void {
        $this->database->beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'select * from "meros_external_connections"')) {
                $this->database->getSchemaBuilder()->drop('meros_external_connections');
            }
        });

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->integration->ready();
    }

    public function testTokenOperationsUseTheRequestedEnvironmentForAllUsers(): void {
        $this->database->table('meros_external_connections')->insert([
            'integration_id' => 'provider_readiness',
            'environment' => 'production',
            'user_id' => 1,
            'status' => 'connected',
            'access_token' => null,
        ]);

        self::assertSame(2, $this->integration->revokeToken('production'));
        $revoked = $this->database->table('meros_external_connections')
            ->where('environment', 'production')
            ->where('user_id', 1)
            ->first();
        self::assertSame('revoked', $revoked->status);
        self::assertSame(0, $revoked->is_active);

        self::assertSame(2, $this->integration->deleteToken('production'));
        self::assertSame(0, $this->database->table('meros_external_connections')
            ->where('environment', 'production')
            ->where('user_id', 2)
            ->count());
        self::assertSame('sandbox', $this->integration->getCurrentEnvironment());
    }

    public function testOAuthEnvironmentOverrideIsPreservedThroughTheCallbackState(): void {
        $this->database->table('meros_external_connections')->where('environment', 'production')->delete();
        $url = $this->integration->startAuthFlowForEnvironment('production');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

        self::assertStringStartsWith('meros_env_', $params['state']);
        self::assertSame('sandbox', $this->integration->getCurrentEnvironment());

        $environment = (new ReflectionMethod(ReadinessOAuth::class, 'resolveAuthorizationEnvironment'))
            ->invoke($this->integration, ['state' => $params['state']]);
        self::assertSame('production', $environment);

        (new ReflectionMethod(IntegrationContract::class, 'overrideEnvironment'))
            ->invoke($this->integration, $environment);
        self::assertSame('production', $this->integration->getCurrentEnvironment());

        (new ReflectionMethod(IntegrationContract::class, 'clearEnvironmentOverride'))
            ->invoke($this->integration);
        self::assertSame('sandbox', $this->integration->getCurrentEnvironment());
    }

    public function testAuthorizationChecksConnectionsInTheRequestedEnvironment(): void {
        self::assertSame('', $this->integration->startAuthFlowForEnvironment('production'));
        $this->database->table('meros_external_connections')->where('environment', 'production')->delete();
        self::assertNotSame('', $this->integration->startAuthFlowForEnvironment('production'));
        self::assertSame('sandbox', $this->integration->getCurrentEnvironment());
        self::assertSame('', $this->integration->startAuthFlow());
    }

    public function testOAuthCallbackUrlIsGeneratedForDisplayAndBothRequests(): void {
        $expected = 'https://example.test/wp-admin/admin-post.php?action=meros_integration_oauth_authorisation_callback_provider_readiness';
        $GLOBALS['options']['readiness_options']['return_url_sandbox'] = 'https://old.example.test/callback';
        $this->database->table('meros_external_connections')->where('environment', 'sandbox')->delete();

        $url = $this->integration->startAuthFlow();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        self::assertSame($expected, $params['redirect_uri']);

        $schema = (new ReflectionMethod(ReadinessOAuth::class, 'getTokenRequestPayload'))->invoke($this->integration);
        $payload = (new ReflectionMethod(ReadinessOAuth::class, 'buildRequestPayload'))->invoke($this->integration, $schema);
        self::assertSame($expected, $payload['redirect_uri']);

        ob_start();
        (new ReflectionMethod(ReadinessOAuth::class, 'renderCallbackUrl'))->invoke($this->integration);
        $html = ob_get_clean();
        self::assertStringContainsString('<code>' . $expected . '</code>', $html);
        self::assertStringNotContainsString('<input', $html);
    }

    public function testStandardOAuthTokenExpiryIsDerivedFromExpiresIn(): void {
        $parse = new ReflectionMethod(ReadinessOAuth::class, 'parseTokenResponse');
        $before = time();
        $response = $parse->invoke($this->integration, ['access_token' => 'token', 'expires_in' => 3600]);

        self::assertGreaterThanOrEqual($before, $response['issued_at']);
        self::assertLessThanOrEqual(time(), $response['issued_at']);
        self::assertSame($response['issued_at'] + 3600, $response['expires_at']);

        $response = $parse->invoke($this->integration, [
            'access_token' => 'token',
            'issued_at' => 1000,
            'expires_at' => 2000,
            'expires_in' => 3600,
        ]);
        self::assertSame(2000, $response['expires_at']);

        $response = $parse->invoke($this->integration, [
            'access_token' => 'token',
            'issued_at' => 1700000000000,
            'expires_in' => 3600,
        ]);
        self::assertSame(1700003600, $response['expires_at']);
    }

    public function testPublicOAuthClientsUsePkceAndDoNotSendASecret(): void {
        $integration = (new ReflectionClass(PublicReadinessOAuth::class))->newInstanceWithoutConstructor();
        $integration->initialiseForTest('provider_readiness', $this->settings);
        $this->database->table('meros_external_connections')->where('environment', 'production')->delete();
        $url = $integration->startAuthFlowForEnvironment('production');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

        self::assertSame('S256', $params['code_challenge_method']);
        self::assertNotEmpty($params['code_challenge']);
        $payload = (new ReflectionMethod(PublicReadinessOAuth::class, 'getTokenRequestPayload'))->invoke($integration);
        self::assertSame('{client_id}', $payload['client_id']);
        self::assertArrayNotHasKey('client_secret', $payload);
    }

    public function testBasicOAuthAuthenticationEncodesCredentialsAndRemovesThemFromPayload(): void {
        $integration = (new ReflectionClass(BasicReadinessOAuth::class))->newInstanceWithoutConstructor();
        $integration->initialiseForTest('provider_readiness', $this->settings);
        $headers = [];
        $payload = ['client_id' => 'client +id', 'client_secret' => 'sec:ret /?', 'grant_type' => 'refresh_token'];
        $args = [&$headers, &$payload];
        (new ReflectionMethod(ReadinessOAuth::class, 'applyTokenClientAuthentication'))->invokeArgs($integration, $args);

        self::assertSame('Basic ' . base64_encode('client+%2Bid:sec%3Aret+%2F%3F'), $headers['Authorization']);
        self::assertSame(['grant_type' => 'refresh_token'], $payload);
    }

    public function testOAuthUrlAndTokenFormatSupportCommonProviderVariations(): void {
        $url = (new ReflectionMethod(ReadinessOAuth::class, 'buildRequestUrl'))
            ->invoke($this->integration, 'https://example.test/authorize?existing=1#fragment', ['scope' => 'mail send']);
        self::assertSame('https://example.test/authorize?existing=1&scope=mail+send#fragment', $url);

        $integration = (new ReflectionClass(JsonReadinessOAuth::class))->newInstanceWithoutConstructor();
        self::assertSame('application/json', (new ReflectionMethod(JsonReadinessOAuth::class, 'getTokenRequestHeaders'))->invoke($integration)['Content-Type']);
        self::assertSame('json', (new ReflectionMethod(JsonReadinessOAuth::class, 'getRefreshTokenRequestFormat'))->invoke($integration));
        $refreshOnly = (new ReflectionClass(JsonRefreshReadinessOAuth::class))->newInstanceWithoutConstructor();
        self::assertSame('application/json', (new ReflectionMethod(JsonRefreshReadinessOAuth::class, 'getRefreshTokenRequestHeaders'))->invoke($refreshOnly)['Content-Type']);
    }

    public function testConnectRequiresCurrentEnvironmentRequiredFieldsOnly(): void {
        foreach (['client_id_sandbox', 'client_secret_sandbox', 'tenant_id_sandbox', 'client_id_production'] as $name) {
            $setting = (new ReflectionClass(Setting::class))->newInstanceWithoutConstructor();
            (new ReflectionMethod(Setting::class, 'identifier'))->invoke($setting, 'name', 'snake');
            (new ReflectionProperty(DataItem::class, 'name'))->setValue($setting, $name);
            $field = (new ReflectionClass(Text::class))->newInstanceWithoutConstructor();
            $field->required();
            (new ReflectionProperty(DataItem::class, 'field'))->setValue($setting, $field);
            $this->settings->__pushItem($setting);
        }
        (new ReflectionProperty(IntegrationContract::class, 'settingEnvironments'))->setValue($this->integration, [
            'client_id_sandbox' => 'sandbox',
            'client_secret_sandbox' => 'sandbox',
            'tenant_id_sandbox' => 'sandbox',
            'client_id_production' => 'production',
        ]);
        $this->database->table('meros_external_connections')->where('environment', 'sandbox')->delete();
        $canConnect = new ReflectionMethod(ReadinessOAuth::class, 'canConnect');
        self::assertFalse($canConnect->invoke($this->integration));
        $GLOBALS['options']['readiness_options']['tenant_id_sandbox'] = '   ';
        self::assertFalse($canConnect->invoke($this->integration));
        $GLOBALS['options']['readiness_options']['tenant_id_sandbox'] = 'tenant';
        self::assertTrue($canConnect->invoke($this->integration));
        $GLOBALS['options']['readiness_options']['client_id_production'] = '';
        self::assertTrue($canConnect->invoke($this->integration));
    }

    public function testPkceVerifiersAreBoundToIndividualAuthorizationAttempts(): void {
        $integration = (new ReflectionClass(PublicReadinessOAuth::class))->newInstanceWithoutConstructor();
        $integration->initialiseForTest('provider_readiness', $this->settings);
        $this->database->table('meros_external_connections')->where('environment', 'production')->delete();
        parse_str((string) parse_url($integration->startAuthFlowForEnvironment('production'), PHP_URL_QUERY), $first);
        parse_str((string) parse_url($integration->startAuthFlowForEnvironment('production'), PHP_URL_QUERY), $second);
        $consume = new ReflectionMethod(PublicReadinessOAuth::class, 'consumePkceCodeVerifier');
        $secondVerifier = $consume->invoke($integration, $second['state']);
        $firstVerifier = $consume->invoke($integration, $first['state']);
        self::assertNotSame($firstVerifier, $secondVerifier);
        foreach ([[$first, $firstVerifier], [$second, $secondVerifier]] as [$params, $verifier]) {
            self::assertSame($params['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));
        }
        $this->expectException(\RuntimeException::class);
        $consume->invoke($integration, $first['state']);
    }

    public function testOauthErrorsDoNotDisableAnExistingConnection(): void {
        (new ReflectionMethod(ReadinessOAuth::class, 'logOauthError'))->invoke($this->integration, 'Invalid authorization state');
        self::assertSame('connected', $this->database->table('meros_external_connections')->where('environment', 'sandbox')->value('status'));
        self::assertSame('Invalid authorization state', $this->integration->errors[0][0]);
    }

    public function testRefreshUsesNewerTokenAndTransientFailureDoesNotExpireConnection(): void {
        $encrypter = new Encrypter(str_repeat('a', 32), 'AES-256-CBC');
        $this->database->table('meros_external_connections')->where('environment', 'sandbox')->update([
            'is_active' => true,
            'refresh_token' => $encrypter->encryptString('refresh-token'),
        ]);
        $client = new ReadinessHttpClient();
        (new ReflectionProperty(IntegrationContract::class, 'httpClient'))->setValue($this->integration, $client);
        $refresh = new ReflectionMethod(ReadinessOAuth::class, 'refreshToken');
        self::assertSame('sandbox-token', $refresh->invoke($this->integration, 'old-token'));
        self::assertCount(0, $client->requests);
        self::assertNull($refresh->invoke($this->integration, 'sandbox-token'));
        self::assertCount(1, $client->requests);
        self::assertSame('connected', $this->database->table('meros_external_connections')->where('environment', 'sandbox')->value('status'));
    }

    public function testRefreshPersistsRotatedTokensAndExpiresOnlyAnInvalidGrant(): void {
        $encrypter = new Encrypter(str_repeat('a', 32), 'AES-256-CBC');
        $this->database->table('meros_external_connections')->where('environment', 'sandbox')->update([
            'is_active' => true,
            'refresh_token' => $encrypter->encryptString('refresh-token'),
        ]);
        $client = new ReadinessHttpClient();
        $client->status = 200;
        $client->body = '{"access_token":"new-access","refresh_token":"new-refresh","expires_in":3600}';
        (new ReflectionProperty(IntegrationContract::class, 'httpClient'))->setValue($this->integration, $client);
        $refresh = new ReflectionMethod(ReadinessOAuth::class, 'refreshToken');
        self::assertSame('new-access', $refresh->invoke($this->integration, 'sandbox-token'));
        self::assertSame('new-access', $refresh->invoke($this->integration, 'sandbox-token'));
        self::assertCount(1, $client->requests);
        $row = $this->database->table('meros_external_connections')->where('environment', 'sandbox')->first();
        self::assertSame('new-refresh', $encrypter->decryptString($row->refresh_token));
        self::assertSame('connected', $row->status);

        $client->status = 400;
        $client->body = '{"error":"invalid_grant"}';
        self::assertNull($refresh->invoke($this->integration, 'new-access'));
        self::assertSame('expired', $this->database->table('meros_external_connections')->where('environment', 'sandbox')->value('status'));
    }

    public function testConnectionCreationEnforcesUniqueNonNullEnvironments(): void {
        $schema = $this->database->getSchemaBuilder();
        $schema->drop('meros_external_connections');
        $creator = require dirname(__DIR__, 2) . '/src/database/tables/003_meros_external_connections/create_meros_external_connections_table.php';
        $creator->__init();
        $definition = (new ReflectionProperty(TableCreator::class, 'definition'))->getValue($creator);
        $schema->create('meros_external_connections', $definition->callback);

        $connections = $this->database->table('meros_external_connections');
        $connections->insert(['label' => 'default', 'integration_id' => 'provider']);
        self::assertSame('default', (clone $connections)->where('label', 'default')->value('environment'));
        $connections->insert(['label' => 'sandbox', 'integration_id' => 'provider', 'environment' => 'sandbox']);
        $connections->insert(['label' => 'other', 'integration_id' => 'other', 'environment' => 'default']);

        try {
            $connections->insert(['label' => 'duplicate', 'integration_id' => 'provider', 'environment' => 'default']);
            self::fail('Duplicate integration environments must be rejected.');
        } catch (\Illuminate\Database\QueryException $exception) {
            self::assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
        }
        try {
            $connections->insert(['label' => 'null', 'integration_id' => 'new', 'environment' => null]);
            self::fail('Null environments must be rejected.');
        } catch (\Illuminate\Database\QueryException $exception) {
            self::assertStringContainsString('NOT NULL constraint failed', $exception->getMessage());
        }
        self::assertSame(3, $connections->count());
    }

    public function testReconnectingAsAnotherAdministratorReusesTheSiteConnection(): void {
        $this->database->table('meros_external_connections')->where('environment', 'sandbox')->update(['status' => 'revoked']);
        $GLOBALS['userId'] = 2;
        (new ReflectionMethod(ReadinessOAuth::class, 'storeToken'))->invoke($this->integration, ['access_token' => 'new-token']);

        $rows = $this->database->table('meros_external_connections')->where('environment', 'sandbox')->get();
        self::assertCount(1, $rows);
        self::assertSame(2, $rows[0]->user_id);
        self::assertSame('connected', $rows[0]->status);
        self::assertTrue($this->integration->ready());
    }

    public function testRevocationRequiresAnAdministratorAndTheCorrectIntegration(): void {
        (new ReflectionMethod(ReadinessOAuth::class, 'initRevokeConnectionCallback'))->invoke($this->integration);
        $revoke = $GLOBALS['integrationActions']['wp_ajax_meros_integration_revoke_connection_provider_readiness'];
        $_POST['connection_id'] = 1;
        $GLOBALS['canManageIntegrations'] = false;
        try {
            $revoke();
            self::fail('A non-administrator must be rejected.');
        } catch (\IntegrationAjaxResponse $response) {
            self::assertSame(403, $response->status);
        }

        $GLOBALS['canManageIntegrations'] = true;
        $this->database->table('meros_external_connections')->where('id', 1)->update(['integration_id' => 'another_integration']);
        try {
            $revoke();
            self::fail("Another integration's connection must not be accessible.");
        } catch (\IntegrationAjaxResponse $response) {
            self::assertSame(404, $response->status);
        }
    }

    public function testEnvironmentSwitchAjaxRespectsConfiguration(): void {
        $container = new Container();
        $container->instance('config', new Repository());
        Container::setInstance($container);
        $settings = (new ReflectionClass(SwitchTestSettings::class))->newInstanceWithoutConstructor();
        $settings->initialiseForTest('readiness_options');
        $integration = (new ReflectionClass(ReadinessOAuth::class))->newInstanceWithoutConstructor();
        $integration->initialiseForTest('provider_readiness', $settings);
        (new ReflectionMethod(IntegrationContract::class, 'initEnvironmentSwitch'))->invoke($integration);
        $switch = $GLOBALS['integrationActions']['wp_ajax_meros_switch_integration_environment_provider_readiness'];
        $_POST['env'] = 'production';

        config(['integrations.provider_readiness.allow_environment_switching' => false]);
        try {
            $switch();
            self::fail('A disabled switch must reject the request.');
        } catch (\IntegrationAjaxResponse $response) {
            self::assertFalse($response->success);
            self::assertSame(403, $response->status);
            self::assertSame([], $settings->writes);
        }

        config(['integrations.provider_readiness.allow_environment_switching' => true]);
        try {
            $switch();
            self::fail('The response must be sent.');
        } catch (\IntegrationAjaxResponse $response) {
            self::assertTrue($response->success);
            self::assertSame(['provider_readiness_current_environment' => 'production'], $settings->writes);
        }
    }

    public function testRegistrationResolvesIdentifiersClassesAndFacades(): void {
        $container = new Container();
        $container->instance('meros.helpers.registers', new RegistersRegistry());
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();
        $register = new Integrations();
        self::assertSame(\MM\Meros\Facades\Integrations::class, $register->getFacade());
        self::assertSame($register, $container->make('meros.helpers.registers')->getRegisterFor(IntegrationContract::class));
        (new ReflectionProperty(Register::class, 'features'))->setValue($register, collect([$this->integration]));
        self::assertSame($this->integration, $register->connect('provider_readiness'));
        self::assertSame($this->integration, $register->connect('readiness_o_auth'));
        self::assertSame($this->integration, $register->connect(ReadinessOAuth::class));
        $container->instance('meros.registers.integrations', $register);
        self::assertSame($this->integration, \MM\Meros\Facades\Integrations::connect('provider_readiness'));
        try {
            $register->connect('missing');
            self::fail('An unregistered identifier must fail.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('not registered', $exception->getMessage());
        }
        $duplicate = (new ReflectionClass(ReadinessOAuth::class))->newInstanceWithoutConstructor();
        $duplicate->initialiseForTest('other_readiness', $this->settings);
        (new ReflectionProperty(Register::class, 'features'))->setValue($register, collect([$this->integration, $duplicate]));
        try {
            $register->connect('readiness_o_auth');
            self::fail('An ambiguous short name must fail.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('ambiguous', $exception->getMessage());
        }
        self::assertSame($duplicate, $register->connect('other_readiness'));
    }
}
