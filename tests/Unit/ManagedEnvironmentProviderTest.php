<?php

namespace MM\Meros\Tests\Unit;

use Illuminate\Support\Facades\Config;
use MM\Meros\Testing\TestCase;

class ManagedEnvironmentProviderTest extends TestCase {
    private string $managedFile;
    private $previous;

    /**
     * Installs a managed configuration before the application boots.
     *
     * @return void
     */
    protected function setUp(): void {
        $this->previous = getenv('MEROS_PORTAL_ENVIRONMENTS_FILE');
        $this->managedFile = dirname(__DIR__) . '/.managed-provider-' . getmypid() . '.json';
        file_put_contents($this->managedFile, json_encode([
            'portal' => ['environment' => 'development'],
            'remote_environments' => [
                'development' => [
                    'url' => 'https://dev.example.com',
                    'path' => '/var/www/html/public',
                    'ssh' => ['host' => 'www-data@dev', 'port' => 2222, 'key' => '/run/meros-sync/id', 'known_hosts' => '/run/meros-sync/known_hosts'],
                ],
            ],
            'sync_templates' => [],
        ]));
        putenv('MEROS_PORTAL_ENVIRONMENTS_FILE=' . $this->managedFile);
        parent::setUp();
    }

    /**
     * Restores the process environment and removes the managed fixture.
     *
     * @return void
     */
    protected function tearDown(): void {
        parent::tearDown();
        putenv($this->previous === false ? 'MEROS_PORTAL_ENVIRONMENTS_FILE' : 'MEROS_PORTAL_ENVIRONMENTS_FILE=' . $this->previous);
        unlink($this->managedFile);
    }

    /**
     * Checks Laravel consumers see the same managed config as the manager.
     *
     * @return void
     */
    public function testManagedConfigurationIsPublishedToLaravel(): void {
        self::assertSame('development', Config::get('environments.portal.environment'));
        self::assertSame('www-data@dev', Config::get('environments.remote_environments.development.ssh.host'));
    }
}
