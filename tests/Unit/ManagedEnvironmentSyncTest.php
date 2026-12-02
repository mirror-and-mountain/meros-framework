<?php

namespace MM\Meros\Tests\Unit;

use MM\Meros\Scripts\EnvironmentManager;
use MM\Meros\Scripts\EnvironmentCommands;
use MM\Meros\Scripts\ManagedEnvironmentConfig;
use MM\Meros\Scripts\ManagedEnvironmentSync;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ManagedEnvironmentSyncTest extends TestCase {
    private string $scratch;
    private array $environment;

    /**
     * Creates isolated project-local fixtures and records the process environment.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->scratch = dirname(__DIR__) . '/.managed-sync-test-' . getmypid();
        mkdir($this->scratch, 0700, true);
        foreach (['MEROS_PORTAL_ENVIRONMENTS_FILE', 'MEROS_TEST_LOG', 'MEROS_TEST_EMPTY', 'MEROS_TEST_EXPORT_FAIL', 'PATH', 'TMPDIR'] as $name) {
            $this->environment[$name] = getenv($name);
        }
        putenv('MEROS_PORTAL_ENVIRONMENTS_FILE');
    }

    /**
     * Removes test files and restores the process environment.
     *
     * @return void
     */
    protected function tearDown(): void {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->scratch, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->scratch);
        parent::tearDown();
    }

    /**
     * Provides representative managed endpoint and policy data.
     *
     * @return array The managed configuration.
     */
    private function config(): array {
        $endpoint = static function (string $host): array {
            return [
                'url' => 'https://' . $host . '.example.com',
                'path' => '/var/www/html/public',
                'ssh' => ['host' => 'www-data@' . $host, 'port' => 2222, 'key' => '/run/meros-sync/id', 'known_hosts' => '/run/meros-sync/known_hosts'],
                'options' => [],
            ];
        };
        return [
            'portal' => ['environment' => 'development'],
            'remote_environments' => [
                'development' => $endpoint('dev'),
                'staging' => $endpoint('stage'),
                'production' => $endpoint('prod'),
            ],
            'sync_templates' => [],
        ];
    }

    /**
     * Writes and loads an explicit managed configuration.
     *
     * @param array $config The configuration to write.
     * @return array The loaded configuration.
     */
    private function load(array $config): array {
        $file = $this->scratch . '/environments.json';
        file_put_contents($file, json_encode($config));
        putenv('MEROS_PORTAL_ENVIRONMENTS_FILE=' . $file);
        return ManagedEnvironmentConfig::load();
    }

    /**
     * Checks absent managed config preserves the legacy initialization path.
     *
     * @return void
     */
    public function testAbsentManagedFileFallsBackToLegacy(): void {
        if (file_exists('/run/meros-sync/environments.json')) {
            self::markTestSkipped('A managed installation is present.');
        }
        self::assertNull(ManagedEnvironmentConfig::load());
        mkdir($this->scratch . '/vendor/mirror-and-mountain/meros-framework/src', 0700, true);
        mkdir($this->scratch . '/.devcontainer/keys', 0700, true);
        mkdir($this->scratch . '/config', 0700);
        file_put_contents($this->scratch . '/.devcontainer/keys/id', 'fixture');
        file_put_contents($this->scratch . '/config/environments.php', '<?php return ' . var_export([
            'remote_environments' => ['development' => [
                'url' => 'https://legacy.example.com',
                'path' => '/site',
                'ssh' => ['host' => 'legacy.example.com', 'user' => 'deploy', 'port' => 22, 'key' => 'id'],
                'db' => ['prefix' => 'wp_'],
            ]],
        ], true) . ';');
        $manager = EnvironmentManager::get('development', $this->scratch);
        self::assertSame('', $manager->getError());
        self::assertSame('https://legacy.example.com', $manager->getConfig()['url']);
        self::assertStringContainsString('deploy@legacy.example.com', $manager->getSSHCommand());
    }

    /**
     * Checks managed managers need no devcontainer and retain the mounted paths.
     *
     * @return void
     */
    public function testManagedManagerLoadsConfigWithoutDevcontainer(): void {
        $config = $this->load($this->config());
        self::assertSame($config['remote_environments']['staging'], EnvironmentManager::get('staging', $this->scratch)->getConfig());
    }

    /**
     * Checks explicit missing or invalid configurations never fall back.
     *
     * @return void
     */
    public function testMissingAndMalformedConfigFailClosed(): void {
        putenv('MEROS_PORTAL_ENVIRONMENTS_FILE=' . $this->scratch . '/missing');
        try {
            ManagedEnvironmentConfig::load();
            self::fail('Missing explicit configuration was accepted.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('missing or unreadable', $exception->getMessage());
        }
        $file = $this->scratch . '/invalid.json';
        file_put_contents($file, '{');
        putenv('MEROS_PORTAL_ENVIRONMENTS_FILE=' . $file);
        self::assertStringContainsString('Invalid managed environments JSON', EnvironmentManager::get('development', $this->scratch)->getError());
    }

    /**
     * Checks unsafe inputs and production fallback policies are rejected.
     *
     * @return void
     */
    public function testPoliciesAndEndpointsFailClosed(): void {
        $config = $this->config();
        $config['remote_environments']['staging']['path'] = "/var/www/html';touch BAD";
        try {
            $this->load($config);
            self::fail('Unsafe path was accepted.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Invalid managed environment', $exception->getMessage());
        }
        $config = $this->load($this->config());
        self::assertSame(['theme'], ManagedEnvironmentSync::plan($config, 'development', 'staging')['operations']);
        self::assertSame(['theme'], ManagedEnvironmentSync::plan($config, 'staging', 'production')['operations']);
        try {
            ManagedEnvironmentSync::plan($config, 'development', 'production');
            self::fail('Unconfigured production policy was accepted.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('explicit pair-specific', $exception->getMessage());
        }
        $config['sync_templates']['production_to_development'] = ['tables' => ['posts' => false]];
        $this->expectExceptionMessage('contains no operations');
        ManagedEnvironmentSync::plan($config, 'production', 'development');
    }

    /**
     * Rejects injected rule patterns and aliases pointing to the same endpoint.
     *
     * @return void
     */
    public function testUnsafeRulesAndIdenticalEndpointsAreRejected(): void {
        $config = $this->config();
        $config['sync_templates']['development_to_staging'] = ['uploads' => ['include' => ['$(touch injected)']]];
        try {
            $this->load($config);
            self::fail('Unsafe rule was accepted.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Unsafe managed uploads rule', $exception->getMessage());
        }
        $config = $this->load($this->config());
        $config['remote_environments']['staging'] = $config['remote_environments']['development'];
        $this->expectExceptionMessage('same managed site');
        ManagedEnvironmentSync::plan($config, 'development', 'staging');
    }

    /**
     * Executes selected scripts against fake binaries and checks the resulting commands.
     *
     * @return void
     */
    public function testSelectedRulesUseStrictSshAndOnlySelectedTables(): void {
        $config = $this->config();
        $config['sync_templates']['development_to_staging'] = [
            'theme' => ['include' => ['*.php'], 'exclude' => ['private/']],
            'plugins' => ['hello-dolly' => false],
            'uploads' => false,
            'tables' => ['posts' => true, 'users' => false],
        ];
        $plan = ManagedEnvironmentSync::plan($this->load($config), 'development', 'staging');
        self::assertSame(['theme', 'plugins', 'db'], $plan['operations']);
        self::assertSame(['posts'], $plan['policy']['tables']);
        $fixtures = dirname(__DIR__) . '/Fixtures/managed-sync';
        putenv('PATH=' . $fixtures . ':' . $this->environment['PATH']);
        putenv('TMPDIR=' . $this->scratch);
        putenv('MEROS_TEST_LOG=' . $this->scratch . '/commands.log');
        ManagedEnvironmentSync::execute($plan, [
            'theme_slug' => 'example-theme', 'activate_plugins' => false,
            'composer_update' => false, 'drop_tables' => false, 'search_replace' => true,
        ]);
        $log = file_get_contents($this->scratch . '/commands.log');
        self::assertStringContainsString('StrictHostKeyChecking=yes', $log);
        self::assertStringContainsString('UserKnownHostsFile=/run/meros-sync/known_hosts', $log);
        self::assertStringNotContainsString('StrictHostKeyChecking=no', $log);
        self::assertStringContainsString('--tables=', $log);
        self::assertStringContainsString('wp_posts', $log);
        self::assertStringNotContainsString('wp_users', $log);
        self::assertStringContainsString('--include=*.php', $log);
        self::assertStringContainsString('--exclude=private/', $log);
        self::assertStringContainsString('--exclude=/hello-dolly/***', $log);
        self::assertStringNotContainsString('wp-content/uploads', $log);
        self::assertStringNotContainsString('--delete', $log);
    }

    /**
     * Ensures a failed export cannot start a destination import.
     *
     * @return void
     */
    public function testFailedExportDoesNotImport(): void {
        $config = $this->config();
        $config['sync_templates']['development_to_staging'] = ['tables' => ['posts' => true]];
        $plan = ManagedEnvironmentSync::plan($this->load($config), 'development', 'staging');
        putenv('PATH=' . dirname(__DIR__) . '/Fixtures/managed-sync:' . $this->environment['PATH']);
        putenv('TMPDIR=' . $this->scratch);
        putenv('MEROS_TEST_LOG=' . $this->scratch . '/commands.log');
        putenv('MEROS_TEST_EXPORT_FAIL=1');
        try {
            ManagedEnvironmentSync::execute($plan, ['drop_tables' => false, 'search_replace' => true]);
            self::fail('Failed export was accepted.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('sync failed', $exception->getMessage());
        }
        self::assertStringNotContainsString('wp db import', file_get_contents($this->scratch . '/commands.log'));
    }

    /**
     * Ensures an empty file selection cannot write to the destination.
     *
     * @return void
     */
    public function testEmptyFileSelectionDoesNotWrite(): void {
        $plan = ManagedEnvironmentSync::plan($this->load($this->config()), 'development', 'staging');
        putenv('PATH=' . dirname(__DIR__) . '/Fixtures/managed-sync:' . $this->environment['PATH']);
        putenv('TMPDIR=' . $this->scratch);
        putenv('MEROS_TEST_LOG=' . $this->scratch . '/commands.log');
        putenv('MEROS_TEST_EMPTY=1');
        try {
            ManagedEnvironmentSync::execute($plan, ['theme_slug' => 'example-theme']);
            self::fail('Empty selection was accepted.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('sync failed', $exception->getMessage());
        }
        self::assertStringNotContainsString('mkdir -p', file_get_contents($this->scratch . '/commands.log'));
    }

    /**
     * Checks selected options can sync without exporting the database or interpolating values.
     *
     * @return void
     */
    public function testOptionsOnlyUseStandardInput(): void {
        $config = $this->config();
        $config['sync_templates']['development_to_staging'] = ['options' => ['theme_mods']];
        $config['remote_environments']['staging']['options'] = ['custom' => "'; touch injected; #"];
        $plan = ManagedEnvironmentSync::plan($this->load($config), 'development', 'staging');
        putenv('PATH=' . dirname(__DIR__) . '/Fixtures/managed-sync:' . $this->environment['PATH']);
        putenv('TMPDIR=' . $this->scratch);
        putenv('MEROS_TEST_LOG=' . $this->scratch . '/commands.log');
        ManagedEnvironmentSync::execute($plan, []);
        $log = file_get_contents($this->scratch . '/commands.log');
        self::assertStringContainsString('wp option get', $log);
        self::assertStringContainsString('wp option update', $log);
        self::assertStringNotContainsString("' - --format=json", $log);
        self::assertStringNotContainsString('wp db export', $log);
        self::assertStringNotContainsString('touch injected', $log);
    }

    /**
     * Exercises the WP-CLI entry point and forwards the standard confirmation flag.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @return void
     */
    public function testCliRunsManagedPolicyAndPassesConfirmationFlags(): void {
        require dirname(__DIR__) . '/Fixtures/managed-sync/cli.php';
        $config = $this->config();
        $config['sync_templates']['staging_to_production'] = ['uploads' => ['include' => ['2026/**']]];
        $this->load($config);
        $fixtures = dirname(__DIR__) . '/Fixtures/managed-sync';
        putenv('PATH=' . $fixtures . ':' . $this->environment['PATH']);
        putenv('TMPDIR=' . $this->scratch);
        putenv('MEROS_TEST_LOG=' . $this->scratch . '/commands.log');
        (new EnvironmentCommands())->sync(['staging', 'production'], ['yes' => true]);
        self::assertSame(['yes' => true], \WP_CLI::$confirmations[0][1]);
        $log = file_get_contents($this->scratch . '/commands.log');
        self::assertStringContainsString('wp-content/uploads/', $log);
        self::assertStringContainsString('--include=2026/**', $log);
        self::assertStringNotContainsString('wp db', $log);
    }
}
