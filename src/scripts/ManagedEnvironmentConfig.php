<?php

namespace MM\Meros\Scripts;

use RuntimeException;

class ManagedEnvironmentConfig {
    private const DEFAULT_PATH = '/run/meros-sync/environments.json';
    private const ENVIRONMENTS = ['development', 'staging', 'production'];

    /**
     * Loads and validates the optional portal configuration without requiring Laravel.
     *
     * @return array|null The managed configuration, or null when it is not installed.
     */
    public static function load(): ?array {
        $override = getenv('MEROS_PORTAL_ENVIRONMENTS_FILE');
        $path = $override === false ? self::DEFAULT_PATH : $override;
        if ($override === false && !file_exists($path) && !is_link($path)) {
            return null;
        }
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Managed environments configuration is missing or unreadable: ' . $path);
        }
        try {
            $config = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('Invalid managed environments JSON: ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($config) || !in_array($config['portal']['environment'] ?? null, self::ENVIRONMENTS, true)
            || !isset($config['remote_environments']) || !is_array($config['remote_environments'])
            || !isset($config['sync_templates']) || !is_array($config['sync_templates'])) {
            throw new RuntimeException('Invalid managed environments configuration.');
        }
        foreach ($config['remote_environments'] as $name => $environment) {
            if (!in_array($name, self::ENVIRONMENTS, true) || !is_array($environment)) {
                throw new RuntimeException('Invalid managed environment name or configuration.');
            }
            $ssh = $environment['ssh'] ?? [];
            $url = $environment['url'] ?? '';
            $path = $environment['path'] ?? '';
            if (!is_string($url) || !preg_match('~^https?://[A-Za-z0-9._:/%-]+$~D', $url)
                || filter_var($url, FILTER_VALIDATE_URL) === false
                || !self::safePath($path) || !is_array($ssh)
                || !is_string($ssh['host'] ?? null) || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*@[A-Za-z0-9][A-Za-z0-9_.-]*$/D', $ssh['host'])
                || !isset($ssh['port']) || (!is_string($ssh['port']) && !is_int($ssh['port']))
                || !ctype_digit((string) $ssh['port']) || (int) $ssh['port'] < 1 || (int) $ssh['port'] > 65535
                || !self::safePath($ssh['key'] ?? null) || !self::safePath($ssh['known_hosts'] ?? null)
                || !is_array($environment['options'] ?? [])) {
                throw new RuntimeException('Invalid managed environment configuration for ' . $name . '.');
            }
            foreach (array_keys($environment['options'] ?? []) as $key) {
                if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]+$/D', $key)) {
                    throw new RuntimeException('Invalid destination option in ' . $name . '.');
                }
            }
        }
        if (!isset($config['remote_environments'][$config['portal']['environment']])) {
            throw new RuntimeException('The current portal environment is not configured.');
        }
        foreach ($config['sync_templates'] as $name => $policy) {
            if (!is_string($name) || !preg_match('/^(default|(development|staging|production)_to_(development|staging|production))$/D', $name) || !is_array($policy)) {
                throw new RuntimeException('Invalid managed sync template.');
            }
            self::policy($policy);
        }
        return $config;
    }

    /**
     * Normalizes and validates a managed pair policy.
     *
     * @param array $policy The configured policy.
     * @return array The normalized policy.
     */
    public static function policy(array $policy): array {
        $result = ['theme' => false, 'files' => false, 'uploads' => false, 'plugins' => false, 'tables' => [], 'options' => []];
        foreach ($policy as $key => $value) {
            if (!array_key_exists($key, $result)) {
                throw new RuntimeException('Unknown managed sync policy: ' . $key);
            }
            if (in_array($key, ['theme', 'files', 'uploads', 'plugins'], true)) {
                if (is_bool($value)) {
                    $result[$key] = $value;
                    continue;
                }
                if (!is_array($value)) {
                    throw new RuntimeException('Invalid managed ' . $key . ' policy.');
                }
                if ($value === []) {
                    $result[$key] = false;
                    continue;
                }
                if ($key === 'plugins' && !isset($value['include']) && !isset($value['exclude'])) {
                    $include = [];
                    $exclude = [];
                    foreach ($value as $slug => $enabled) {
                        if (!is_string($slug) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $slug) || !is_bool($enabled)) {
                            throw new RuntimeException('Invalid plugin selection.');
                        }
                        if ($enabled) {
                            $include[] = $slug;
                        } else {
                            $exclude[] = $slug;
                        }
                    }
                    $value = ['include' => $include, 'exclude' => $exclude];
                }
                foreach ($value as $type => $patterns) {
                    if (!in_array($type, ['include', 'exclude'], true) || !is_array($patterns) || !array_is_list($patterns)) {
                        throw new RuntimeException('Invalid managed ' . $key . ' rules.');
                    }
                    foreach ($patterns as $pattern) {
                        if (!is_string($pattern) || $pattern === '' || str_contains($pattern, '..')
                            || !preg_match('~^[A-Za-z0-9_./*?\\[\\]-]+$~D', $pattern)
                            || ($key === 'plugins' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $pattern))) {
                            throw new RuntimeException('Unsafe managed ' . $key . ' rule.');
                        }
                    }
                }
                $result[$key] = ['include' => $value['include'] ?? [], 'exclude' => $value['exclude'] ?? []];
                continue;
            }
            if (!is_array($value)) {
                throw new RuntimeException('Invalid managed ' . $key . ' selection.');
            }
            if ($key === 'tables') {
                foreach ($value as $table => $enabled) {
                    if (!is_string($table) || !preg_match('/^[A-Za-z0-9_]+$/D', $table) || !is_bool($enabled)) {
                        throw new RuntimeException('Invalid table selection.');
                    }
                    if ($enabled) {
                        $result[$key][] = $table;
                    }
                }
            } else {
                foreach ($value as $option) {
                    if (!is_string($option) || !preg_match('/^[A-Za-z0-9_-]+$/D', $option)) {
                        throw new RuntimeException('Invalid option selection.');
                    }
                    $result[$key][] = $option;
                }
            }
        }
        return $result;
    }

    /**
     * Checks that a path is absolute and safe to use in remote commands.
     *
     * @param mixed $path The path to validate.
     * @return bool Whether the path is safe.
     */
    private static function safePath($path): bool {
        return is_string($path) && $path !== '/' && !str_contains($path, '..') && !str_contains($path, '//')
            && !in_array('.', explode('/', $path), true)
            && (bool) preg_match('~^/[A-Za-z0-9_./-]+$~D', $path) && !str_ends_with($path, '/');
    }
}
