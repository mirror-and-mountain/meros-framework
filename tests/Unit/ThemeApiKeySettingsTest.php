<?php

namespace MM\Meros\Tests\Unit {

use Illuminate\Support\Facades\Crypt;
use MM\Meros\App\BaseTheme;
use MM\Meros\Foundations\Testing\WordPressState;
use MM\Meros\Support\Sanitizer;
use MM\Meros\Testing\TestCase;
use ReflectionMethod;

final class ThemeApiKeySettingsTest extends TestCase {
    /**
     * Initializes the one-time notice test state.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        ApiKeyNoticeState::$transients = [];
        ApiKeyNoticeState::$userId = 1;
        ApiKeyNoticeState::$token = 'session-1';
        ApiKeyNoticeState::$authorized = true;
        ApiKeyNoticeState::$failWrite = false;
        $_GET['page'] = 'meros-theme-settings';
    }

    /**
     * Clears the notice page context.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_GET['page']);
        parent::tearDown();
    }

    /**
     * An empty configuration clears keys without updating the option recursively.
     *
     * @return void
     */
    public function test_empty_configuration_removes_stored_keys(): void {
        $settings = $this->prepare(
            ['meros_api_keys_configuration' => [], 'other' => 'unchanged'],
            [
                'meros_api_keys_configuration' => [['meros_api_key_label' => 'old']],
                'meros_api_keys' => ['old' => 'existing-key'],
            ]
        );

        self::assertSame([], $settings['meros_api_keys']);
        self::assertSame([], $settings['meros_api_keys_configuration']);
        self::assertSame('unchanged', $settings['other']);
    }

    /**
     * An empty repeater submits only its hidden template, not an API key row.
     *
     * @return void
     */
    public function test_empty_repeater_ignores_its_submitted_template(): void {
        $settings = $this->prepare(
            ['meros_api_keys_configuration' => [
                -1 => ['meros_api_key_label__template' => ''],
            ]],
            [
                'meros_api_keys_configuration' => [['meros_api_key_label' => 'old']],
                'meros_api_keys' => ['old' => 'existing-key'],
            ]
        );

        self::assertSame([], $settings['meros_api_keys_configuration']);
        self::assertSame([], $settings['meros_api_keys']);
        self::assertSame([], ApiKeyNoticeState::$transients);
    }

    /**
     * An unchanged empty repeater clears stale entries before validating keys.
     *
     * @return void
     */
    public function test_empty_configuration_clears_stale_empty_key(): void {
        $settings = $this->prepare(
            ['meros_api_keys_configuration' => []],
            ['meros_api_keys_configuration' => [], 'meros_api_keys' => ['' => '']]
        );

        self::assertSame([], $settings['meros_api_keys']);
        self::assertSame([], ApiKeyNoticeState::$transients);
    }

    /**
     * A template row alongside a saved row must not create another key.
     *
     * @return void
     */
    public function test_template_does_not_change_existing_configuration(): void {
        $old = [
            'meros_api_keys_configuration' => [['meros_api_key_label' => 'keep']],
            'meros_api_keys' => ['keep' => 'existing-key'],
        ];
        $settings = $this->prepare([
            'meros_api_keys_configuration' => [
                -1 => ['meros_api_key_label__template' => ''],
                0 => ['meros_api_key_label' => 'keep'],
            ],
        ], $old);

        self::assertSame($old['meros_api_keys_configuration'], $settings['meros_api_keys_configuration']);
        self::assertSame('existing-key', Crypt::decryptString($settings['meros_api_keys']['keep']));
        self::assertSame([], ApiKeyNoticeState::$transients);
    }

    /**
     * The option sanitizer must not change existing key labels during updates.
     *
     * @return void
     */
    public function test_sanitized_option_preserves_original_key_labels(): void {
        $old = [
            'meros_api_keys_configuration' => [['meros_api_key_label' => 'My API Key']],
            'meros_api_keys' => ['My API Key' => 'existing-key'],
        ];
        $settings = $this->prepare([
            'meros_api_keys_configuration' => $old['meros_api_keys_configuration'],
            'meros_api_keys' => Sanitizer::sanitize($old['meros_api_keys'], ['type' => 'object']),
        ], $old);

        self::assertSame(['My API Key'], array_keys($settings['meros_api_keys']));
        self::assertSame('existing-key', Crypt::decryptString($settings['meros_api_keys']['My API Key']));
        self::assertSame([], ApiKeyNoticeState::$transients);
    }

    /**
     * Existing keys survive and new rows receive generated keys.
     *
     * @return void
     */
    public function test_changed_configuration_synchronizes_keys(): void {
        $settings = $this->prepare(
            ['meros_api_keys_configuration' => [
                ['meros_api_key_label' => 'keep'],
                ['meros_api_key_label' => 'new'],
            ]],
            [
                'meros_api_keys_configuration' => [
                    ['meros_api_key_label' => 'keep'],
                    ['meros_api_key_label' => 'removed'],
                ],
                'meros_api_keys' => ['keep' => 'existing-key', 'removed' => 'old-key'],
            ]
        );

        self::assertSame('existing-key', Crypt::decryptString($settings['meros_api_keys']['keep']));
        self::assertArrayNotHasKey('removed', $settings['meros_api_keys']);
        self::assertMatchesRegularExpression('/^meros_[0-9a-f]{64}$/', Crypt::decryptString($settings['meros_api_keys']['new']));
        self::assertTrue($settings['meros_api_keys_configuration'][0]['meros_api_key_generated']);
        self::assertTrue($settings['meros_api_keys_configuration'][1]['meros_api_key_generated']);
    }

    /**
     * Unchanged configuration preserves omitted keys and accepts direct key updates.
     *
     * @return void
     */
    public function test_unchanged_configuration_preserves_keys(): void {
        $old = [
            'meros_api_keys_configuration' => [['meros_api_key_label' => 'keep']],
            'meros_api_keys' => ['keep' => 'existing-key'],
        ];
        $omitted = $this->prepare(['meros_api_keys_configuration' => $old['meros_api_keys_configuration']], $old);
        $updated = $this->prepare([
            'meros_api_keys_configuration' => $old['meros_api_keys_configuration'],
            'meros_api_keys' => ['keep' => 'updated-key'],
        ], $old);

        self::assertSame('existing-key', Crypt::decryptString($omitted['meros_api_keys']['keep']));
        self::assertSame('updated-key', Crypt::decryptString($updated['meros_api_keys']['keep']));
    }

    /**
     * Only the creating session can see the saved key, and only once.
     *
     * @return void
     */
    public function test_new_keys_are_encrypted_and_shown_once_after_save(): void {
        $settings = $this->prepare(
            ['meros_api_keys_configuration' => [['meros_api_key_label' => '<client>']]],
            []
        );
        $encrypted = $settings['meros_api_keys']['<client>'];
        $key = Crypt::decryptString($encrypted);
        self::assertStringNotContainsString($key, serialize(ApiKeyNoticeState::$transients));
        self::assertNotSame($key, $encrypted);
        WordPressState::$options['meros_theme_settings'] = $settings;

        ApiKeyNoticeState::$token = 'another-session';
        self::assertSame('', $this->renderNotice());
        ApiKeyNoticeState::$token = 'session-1';
        ApiKeyNoticeState::$userId = 2;
        self::assertSame('', $this->renderNotice());
        ApiKeyNoticeState::$userId = 1;
        $_GET['page'] = 'another-page';
        self::assertSame('', $this->renderNotice());
        $_GET['page'] = 'meros-theme-settings';
        ApiKeyNoticeState::$authorized = false;
        self::assertSame('', $this->renderNotice());
        ApiKeyNoticeState::$authorized = true;

        $notice = $this->renderNotice();
        self::assertStringContainsString('&lt;client&gt;', $notice);
        self::assertStringContainsString($key, $notice);
        self::assertStringContainsString('will not be shown again', $notice);
        self::assertSame('', $this->renderNotice());
    }

    /**
     * Unsuccessful saves must not reveal stale or unrelated keys.
     *
     * @return void
     */
    public function test_unsaved_key_is_not_displayed(): void {
        $this->prepare(['meros_api_keys_configuration' => [['meros_api_key_label' => 'new']]], []);
        WordPressState::$options['meros_theme_settings'] = ['meros_api_keys' => ['new' => Crypt::encryptString('old')]];

        self::assertSame('', $this->renderNotice());
    }

    /**
     * Key creation fails rather than silently losing its one-time notice.
     *
     * @return void
     */
    public function test_failed_notice_storage_prevents_key_creation(): void {
        ApiKeyNoticeState::$failWrite = true;
        $this->expectException(\RuntimeException::class);
        $this->prepare(['meros_api_keys_configuration' => [['meros_api_key_label' => 'new']]], []);
    }

    /**
     * Legacy plaintext keys are encrypted without being displayed again.
     *
     * @return void
     */
    public function test_existing_keys_are_migrated_without_another_notice(): void {
        $old = [
            'meros_api_keys_configuration' => [['meros_api_key_label' => 'existing']],
            'meros_api_keys' => ['existing' => 'legacy-key'],
        ];
        $migrated = $this->prepare($old, $old);
        $savedAgain = $this->prepare($migrated, $migrated);

        self::assertNotSame('legacy-key', $migrated['meros_api_keys']['existing']);
        self::assertSame('legacy-key', Crypt::decryptString($migrated['meros_api_keys']['existing']));
        self::assertSame($migrated['meros_api_keys'], $savedAgain['meros_api_keys']);
        self::assertSame([], ApiKeyNoticeState::$transients);
    }

    /**
     * Multiple generated keys are all included in the one-time notice.
     *
     * @return void
     */
    public function test_multiple_new_keys_are_displayed_together(): void {
        $settings = $this->prepare(['meros_api_keys_configuration' => [
            ['meros_api_key_label' => 'first'],
            ['meros_api_key_label' => 'second'],
        ]], []);
        WordPressState::$options['meros_theme_settings'] = $settings;
        $notice = $this->renderNotice();

        self::assertStringContainsString(Crypt::decryptString($settings['meros_api_keys']['first']), $notice);
        self::assertStringContainsString(Crypt::decryptString($settings['meros_api_keys']['second']), $notice);
        self::assertSame('', $this->renderNotice());
    }

    /**
     * Numeric labels keep their existing keys when the configuration changes.
     *
     * @return void
     */
    public function test_numeric_label_preserves_existing_key(): void {
        $settings = $this->prepare(
            ['meros_api_keys_configuration' => [['meros_api_key_label' => '123', 'meros_api_key_scopes' => ['read']]]],
            [
                'meros_api_keys_configuration' => [['meros_api_key_label' => '123']],
                'meros_api_keys' => [123 => 'existing-key'],
            ]
        );

        self::assertSame('existing-key', Crypt::decryptString($settings['meros_api_keys'][123]));
        self::assertSame([], ApiKeyNoticeState::$transients);
    }

    /**
     * Renders the notice from the stored option.
     *
     * @return string The rendered notice.
     */
    private function renderNotice(): string {
        ob_start();
        try {
            (new ReflectionMethod(BaseTheme::class, 'renderAPIKeyNotice'))->invoke(null, 'meros_theme_settings');
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Applies the API key option filter's preparation logic.
     *
     * @param array $settings Incoming settings.
     * @param mixed $oldSettings Previous settings.
     * @return array Prepared settings.
     */
    private function prepare(array $settings, mixed $oldSettings): array {
        return (new ReflectionMethod(BaseTheme::class, 'prepareAPIKeySettings'))->invoke(null, $settings, $oldSettings);
    }
}

final class ApiKeyNoticeState {
    public static array $transients = [];
    public static int $userId = 1;
    public static string $token = 'session-1';
    public static bool $authorized = true;
    public static bool $failWrite = false;
}
}

namespace MM\Meros\App {
    use MM\Meros\Tests\Unit\ApiKeyNoticeState;

    function get_current_user_id(): int { return ApiKeyNoticeState::$userId; }
    function wp_get_session_token(): string { return ApiKeyNoticeState::$token; }
    function current_user_can(string $capability): bool { return ApiKeyNoticeState::$authorized; }
    function get_transient(string $name): mixed { return ApiKeyNoticeState::$transients[$name] ?? false; }
    function set_transient(string $name, mixed $value, int $expiration): bool {
        if (ApiKeyNoticeState::$failWrite) return false;
        ApiKeyNoticeState::$transients[$name] = $value;
        return true;
    }
    function delete_transient(string $name): bool {
        if (!array_key_exists($name, ApiKeyNoticeState::$transients)) return false;
        unset(ApiKeyNoticeState::$transients[$name]);
        return true;
    }
    function esc_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
}
