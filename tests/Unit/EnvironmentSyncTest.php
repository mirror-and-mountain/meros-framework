<?php

namespace MM\Meros\Tests\Unit;

use MM\Meros\Foundations\Testing\TestCase;
use MM\Meros\Foundations\Testing\WordPressState;
use MM\Meros\Scripts\EnvironmentCommands;
use MM\Meros\Scripts\EnvironmentManager;
use Symfony\Component\Process\Process;

/**
 * Exercises standalone sync directions with isolated local commands.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class EnvironmentSyncTest extends TestCase
{
    private string $theme;
    private string $log;
    private string|false $path;
    private string|false $merosEnvironment;

    /**
     * Create an isolated theme and simulated WordPress and SSH commands.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->theme = $this->directory . '/site/wp-content/themes/example';
        $this->files->ensureDirectoryExists($this->theme . '/vendor/mirror-and-mountain/meros-framework');
        symlink(dirname(__DIR__, 2) . '/src', $this->theme . '/vendor/mirror-and-mountain/meros-framework/src');
        $this->writeFile('site/wp-content/themes/example/.devcontainer/.env', "");
        $this->writeFile('site/wp-content/themes/example/.devcontainer/keys/id', 'test key');
        $remote = [
            'url' => 'https://remote.example.test',
            'path' => '/remote/site',
            'ssh' => ['host' => 'remote.example.test', 'user' => 'deploy', 'port' => '22', 'key' => 'id'],
            'db' => ['prefix' => 'wp_'],
        ];
        $this->writeFile('site/wp-content/themes/example/config/environments.php', '<?php return ' . var_export([
            'remote_environments' => ['development' => $remote, 'staging' => $remote],
        ], true) . ';');
        $this->log = $this->directory . '/commands.log';
        $this->path = getenv('PATH');
        foreach (['ssh', 'rsync', 'wp'] as $command) {
            $file = $this->writeFile('bin/' . $command, <<<'SH'
#!/bin/bash
echo "$(basename "$0") $*" >> "$SYNC_TEST_LOG"
if [ "$(basename "$0")" = wp ] && [ "$1" = db ] && [ "$2" = export ]; then
    printf 'test sql\n' > "$3"
elif [ "$(basename "$0")" = ssh ] && [[ "$*" == *"wp db export"* ]]; then
    printf 'test sql\n'
fi
SH);
            chmod($file, 0755);
        }
        putenv('PATH=' . $this->directory . '/bin:' . $this->path);
        putenv('SYNC_TEST_LOG=' . $this->log);
        $this->merosEnvironment = getenv('MEROS_ENVIRONMENT');
        putenv('MEROS_ENVIRONMENT=true');
        $_ENV['MEROS_ENVIRONMENT'] = 'true';
    }

    /**
     * Restore process state and remove isolated files.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        putenv($this->path === false ? 'PATH' : 'PATH=' . $this->path);
        putenv('SYNC_TEST_LOG');
        putenv($this->merosEnvironment === false ? 'MEROS_ENVIRONMENT' : 'MEROS_ENVIRONMENT=' . $this->merosEnvironment);
        unset($_ENV['MEROS_ENVIRONMENT']);
        parent::tearDown();
    }

    public function testLocalConfigLoadsWithoutEnvSuperglobal(): void
    {
        unset($_ENV['MEROS_ENVIRONMENT']);

        $manager = EnvironmentManager::get('local_dev', $this->theme);

        self::assertSame('', $manager->getError());
    }

    /**
     * @dataProvider nonContainerMarkers
     */
    public function testLocalConfigRequiresTrueProcessMarker(string|false $marker): void
    {
        putenv($marker === false ? 'MEROS_ENVIRONMENT' : 'MEROS_ENVIRONMENT=' . $marker);

        $manager = EnvironmentManager::get('local_dev', $this->theme);

        self::assertSame('Environment configuration not found.', $manager->getError());
    }

    public static function nonContainerMarkers(): array
    {
        return [
            'absent' => [false],
            'disabled' => ['false'],
        ];
    }

    /**
     * Sync each supported operation in its supported directions.
     *
     * @dataProvider supportedDirections
     * @param string $operation The operation to perform.
     * @param string $from The source environment.
     * @param string $to The destination environment.
     * @return void
     */
    public function testSupportedDirections(string $operation, string $from, string $to): void
    {
        $manager = EnvironmentManager::get($from, $this->theme);
        $result = match ($operation) {
            'theme' => $manager->syncTheme($to),
            'database' => $manager->syncDatabase($to, ['posts'], [], [], false, false),
            'plugins' => $manager->syncPlugins($to, 'all', false),
            'uploads' => $manager->syncUploads($to),
        };
        self::assertTrue($result, $manager->getError());
        $log = file_get_contents($this->log);
        self::assertStringContainsString('ssh ', $log);
        self::assertStringContainsString($operation === 'database' ? 'wp db' : 'rsync ', $log);
    }

    /**
     * Provide every supported standalone operation and direction.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function supportedDirections(): array
    {
        return [
            'theme push' => ['theme', 'local', 'development'],
            'database push' => ['database', 'local', 'development'],
            'database pull' => ['database', 'development', 'local'],
            'plugins push' => ['plugins', 'local', 'development'],
            'plugins pull' => ['plugins', 'development', 'local'],
            'uploads push' => ['uploads', 'local', 'development'],
            'uploads pull' => ['uploads', 'development', 'local'],
        ];
    }

    /**
     * Reject invalid manager pairs before launching any sync scripts.
     *
     * @dataProvider invalidManagerDirections
     * @param string $operation The operation to perform.
     * @param string $from The source environment.
     * @param string $to The destination environment.
     * @return void
     */
    public function testManagerRejectsInvalidDirections(string $operation, string $from, string $to): void
    {
        $manager = EnvironmentManager::get($from, $this->theme);
        $result = match ($operation) {
            'theme' => $manager->syncTheme($to),
            'database' => $manager->syncDatabase($to, ['posts']),
            'plugins' => $manager->syncPlugins($to, 'all'),
            'uploads' => $manager->syncUploads($to),
        };
        self::assertFalse($result);
        self::assertStringContainsString('local', $manager->getError());
        self::assertFileDoesNotExist($this->log);
    }

    /**
     * Provide invalid endpoint combinations for each manager operation.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function invalidManagerDirections(): array
    {
        $cases = [];
        foreach (['theme', 'database', 'plugins', 'uploads'] as $operation) {
            $cases[$operation . ' remote to remote'] = [$operation, 'development', 'staging'];
            $cases[$operation . ' local to local'] = [$operation, 'local', 'local'];
        }
        $cases['theme pull'] = ['theme', 'development', 'local'];
        return $cases;
    }

    /**
     * Reject invalid direct script invocations before creating files or running commands.
     *
     * @dataProvider invalidScriptDirections
     * @param string $script The script name.
     * @param string $from The source environment.
     * @param string $to The destination environment.
     * @return void
     */
    public function testScriptsRejectInvalidDirections(string $script, string $from, string $to): void
    {
        $destination = $this->directory . '/must-not-exist';
        $dest = [$to, 'https://dest.test', $destination, 'dest', '22', 'key'];
        $source = [$from, 'https://source.test', '/source', 'source', '22', 'key'];
        $arguments = match ($script) {
            'theme' => array_merge(['example'], $dest, $source),
            'plugins' => array_merge($dest, ['all'], $source),
            'db' => array_merge($dest, $source, ['wp_', 'wp_', 'wp_posts']),
            'uploads' => array_merge($dest, $source),
        };
        $process = new Process(array_merge(['bash', dirname(__DIR__, 2) . '/src/scripts/bin/sync-' . $script . '.sh'], $arguments));
        $process->run();
        self::assertNotSame(0, $process->getExitCode());
        self::assertStringContainsString('local', $process->getErrorOutput());
        self::assertFileDoesNotExist($this->log);
        self::assertDirectoryDoesNotExist($destination);
    }

    /**
     * Provide invalid pairs for every directly executable sync script.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function invalidScriptDirections(): array
    {
        $cases = [];
        foreach (['theme', 'db', 'plugins', 'uploads'] as $script) {
            foreach ([['development', 'staging'], ['local_dev', 'local_dev'], ['local_dev', 'local']] as [$from, $to]) {
                $cases["$script $from to $to"] = [$script, $from, $to];
            }
        }
        $cases['theme pull'] = ['theme', 'development', 'local_dev'];
        return $cases;
    }

    /**
     * Reject invalid command pairs before configuration or confirmation.
     *
     * @dataProvider invalidCliDirections
     * @param array $args The command arguments.
     * @return void
     */
    public function testCliRejectsInvalidDirections(array $args): void
    {
        require dirname(__DIR__) . '/Fixtures/environment-sync/cli.php';
        try {
            (new EnvironmentCommands())->sync($args, ['yes' => true]);
            self::fail('Expected invalid sync direction to fail.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('exactly one "local"', $exception->getMessage());
        }
        self::assertSame([], \WP_CLI::$messages);
        self::assertSame([], \WP_CLI::$confirmations);
        self::assertFileDoesNotExist($this->log);
    }

    /**
     * Exercise both CLI directions with the configured standalone template.
     *
     * @dataProvider cliDirections
     * @param string $from The source environment.
     * @param string $to The destination environment.
     * @param bool $themeSynced Whether the theme should be pushed.
     * @return void
     */
    public function testCliSyncsSupportedDirections(string $from, string $to, bool $themeSynced): void
    {
        require dirname(__DIR__) . '/Fixtures/environment-sync/cli.php';
        $this->createApplication();
        $this->app['config']->set('environments', [
            'remote_environments' => ['development' => []],
            'sync_templates' => ['default' => [
                'tables' => ['posts' => true],
                'plugins' => true,
                'uploads' => true,
            ]],
        ]);
        WordPressState::$theme = $this->theme;
        (new EnvironmentCommands())->sync([$from, $to], ['yes' => true, 'activate-plugins' => false, 'search-replace' => false]);
        self::assertSame(true, \WP_CLI::$confirmations[0][1]['yes']);
        self::assertContains('Environment synchronisation completed successfully.', \WP_CLI::$messages);
        $log = file_get_contents($this->log);
        self::assertStringContainsString('wp db', $log);
        self::assertStringContainsString('/wp-content/plugins/', $log);
        self::assertStringContainsString('/wp-content/uploads/', $log);
        self::assertSame($themeSynced, str_contains($log, 'wp theme activate'));
    }

    /**
     * Provide the supported CLI directions.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function cliDirections(): array
    {
        return [
            'push' => ['local', 'development', true],
            'pull' => ['development', 'local', false],
        ];
    }

    /**
     * Keep an empty table selection from exporting the whole database.
     *
     * @return void
     */
    public function testCliSkipsDatabaseWhenNoTablesAreSelected(): void
    {
        require dirname(__DIR__) . '/Fixtures/environment-sync/cli.php';
        $this->createApplication();
        $this->app['config']->set('environments', [
            'remote_environments' => ['development' => []],
            'sync_templates' => ['default' => ['tables' => [], 'options' => ['theme_mods']]],
        ]);
        WordPressState::$theme = $this->theme;
        (new EnvironmentCommands())->sync(['development', 'local'], ['yes' => true]);
        self::assertContains('No tables selected; database and option sync was skipped.', \WP_CLI::$messages);
        self::assertContains('Environment synchronisation completed successfully.', \WP_CLI::$messages);
        self::assertFileDoesNotExist($this->log);
    }

    /**
     * Provide invalid CLI endpoint combinations.
     *
     * @return array<string, array{array{string, string}}>
     */
    public static function invalidCliDirections(): array
    {
        return [
            'remote to remote' => [['development', 'staging']],
            'local to local' => [['local', 'local']],
            'internal local alias' => [['local', 'local_dev']],
        ];
    }
}
