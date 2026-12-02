<?php

class WP_CLI
{
    public static array $messages = [];
    public static array $confirmations = [];

    /** Record success output. @param string $message Output. @return void */
    public static function success($message): void { self::$messages[] = $message; }
    /** Record warning output. @param string $message Output. @return void */
    public static function warning($message): void { self::$messages[] = $message; }
    /** Record a line of output. @param string $message Output. @return void */
    public static function line($message): void { self::$messages[] = $message; }
    /** Report an error. @param string $message Error. @return never */
    public static function error($message): never { throw new RuntimeException($message); }
    /**
     * Record a confirmation request.
     *
     * @param string $message Prompt.
     * @param array $args Command flags.
     * @return void
     */
    public static function confirm($message, $args = []): void { self::$confirmations[] = [$message, $args]; }
}
