<?php

namespace MM\Meros\Tests\Unit;

use MM\Meros\Scripts\FeatureTestCommands;
use MM\Meros\Testing\FeatureChecks;
use MM\Meros\Testing\TestCase;

/**
 * Tests feature command selection, isolated process arguments and failure propagation.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class FeatureTestCommandsTest extends TestCase
{
    /**
     * Load the shared WP-CLI test double.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        require dirname(__DIR__, 3) . '/meros-foundations/tests/Support/wp-cli.php';
    }

    /**
     * Forward names as environment data, never shell arguments, and select the published suite.
     *
     * @dataProvider categories
     * @param string $category CLI feature category.
     * @return void
     */
    public function test_named_checks_use_the_published_suite_and_isolated_environment(string $category): void
    {
        $runner = $this->writeFile('vendor/bin/phpunit', <<<'PHP'
<?php
echo json_encode([$argv, getenv('MEROS_TEST_FEATURE_TYPE'), getenv('MEROS_TEST_FEATURE_NAME'),
    getenv('MEROS_TEST_FEATURE_PROVIDER'), getenv('MEROS_TEST_THEME_ROOT'), getenv('MEROS_ENVIRONMENT')]);
PHP);
        ob_start();
        try {
            (new FeatureTestCommands($this->app))->{$category}(['name; echo unsafe'], ['provider' => 'theme']);
        } finally {
            $output = ob_get_clean();
        }
        [$arguments, $type, $name, $provider, $root, $environment] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $testing = dirname(__DIR__, 2) . '/src/testing';
        $this->assertSame([$runner, '--no-configuration', '--do-not-cache-result',
            '--bootstrap', $testing . '/bootstrap-features.php', '--testdox',
            $testing . '/ProjectFeatureTest.php'], $arguments);
        $this->assertSame([$category, 'name; echo unsafe', 'theme', $this->directory, 'false'], [$type, $name, $provider, $root, $environment]);
        $this->assertContains('Tests passed.', \WP_CLI::$messages);
    }

    /**
     * Exercise each published category's actual CLI process forwarding.
     *
     * @return array<string, array{string}>
     */
    public static function categories(): array
    {
        return array_combine(FeatureChecks::CATEGORIES, array_map(fn ($category) => [$category], FeatureChecks::CATEGORIES));
    }

    /**
     * Preserve the failing child status for CI instead of reporting success.
     *
     * @return void
     */
    public function test_all_checks_propagate_child_failures(): void
    {
        $this->writeFile('vendor/bin/phpunit', '<?php exit(getenv("MEROS_TEST_FEATURE_NAME") === "" && getenv("MEROS_TEST_FEATURE_TYPE") === "postTypes" ? 2 : 3);');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Exit status: 2');
        (new FeatureTestCommands($this->app))->postTypes([], ['all' => true]);
    }

    /**
     * Reject invalid selectors and unsupported options before starting WordPress.
     *
     * @dataProvider invalidSelections
     * @param string[] $args Positional arguments.
     * @param array<string, mixed> $assoc Named arguments.
     * @param string $message Expected actionable error.
     * @return void
     */
    public function test_invalid_selection_fails_before_launch(array $args, array $assoc, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        (new FeatureTestCommands($this->app))->integrations($args, $assoc);
    }

    /**
     * Supply invalid feature command invocations.
     *
     * @return array<string, array{array, array, string}>
     */
    public static function invalidSelections(): array
    {
        return [
            'missing selector' => [[], [], 'Specify one integrations name or --all'],
            'conflicting selectors' => [['mailer'], ['all' => true], 'Specify one integrations name or --all'],
            'extra names' => [['one', 'two'], [], 'Specify one integrations name or --all'],
            'blank name' => [[' '], [], 'Specify one integrations name or --all'],
            'unsupported option' => [[], ['all' => true, 'suite' => 'unit'], 'Unknown feature-check option --suite'],
            'blank provider' => [[], ['all' => true, 'provider' => ''], 'Provider must be theme'],
        ];
    }
}
