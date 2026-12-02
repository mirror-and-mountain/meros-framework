<?php

class WP_CLI {
    public static array $confirmations = [];
    /** @param string $message The warning. @return void */
    public static function warning($message): void {}
    /** @param string $message The output line. @return void */
    public static function line($message): void {}
    /** @param string $message The success message. @return void */
    public static function success($message): void {}
    /** @param string $message The error message. @return void */
    public static function error($message): void { throw new RuntimeException($message); }
    /**
     * Records the CLI confirmation and flags.
     *
     * @param string $message The prompt.
     * @param array $args The command flags.
     * @return void
     */
    public static function confirm($message, $args = []): void { self::$confirmations[] = [$message, $args]; }
}

/**
 * Returns a test theme path.
 *
 * @return string The theme path.
 */
function get_stylesheet_directory(): string {
    return '/themes/example-theme';
}
