<?php

namespace MM\Meros\Support;

final class ThemeVendorPaths {
    /**
     * Symlinked packages per theme path, mapping each checkout root to its public path.
     *
     * @var array<string, array<string, string>>
     */
    private static array $checkouts = [];

    /**
     * Find the checkout root and its public path relative to the theme.
     *
     * @return array{string, string}|null
     */
    public static function resolveCheckout(string $path, string $themePath): ?array {
        $themePath = rtrim(str_replace('\\', '/', $themePath), '/') . '/';
        $path = str_replace('\\', '/', $path);

        foreach (self::$checkouts[$themePath] ??= self::findCheckouts($themePath) as $root => $publicPath) {
            if (str_starts_with($path, $root)) {
                return [$root, $publicPath];
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private static function findCheckouts(string $themePath): array {
        $checkouts = [];

        foreach (glob($themePath . 'vendor/*/*', GLOB_ONLYDIR) ?: [] as $packagePath) {
            $resolved = realpath($packagePath);
            if ($resolved !== false) {
                $root = str_replace('\\', '/', $resolved) . '/';
                if ($root !== $packagePath . '/') {
                    $checkouts[$root] ??= substr($packagePath, strlen($themePath)) . '/';
                }
            }
        }

        return $checkouts;
    }
}
