<?php

namespace MM\Meros\Scripts;

use RuntimeException;

class ManagedEnvironmentSync {
    /**
     * Builds a validated, non-destructive-by-default sync plan.
     *
     * @param array $config The managed configuration.
     * @param string $from The source environment.
     * @param string $to The destination environment.
     * @return array The plan and selected operations.
     */
    public static function plan(array $config, string $from, string $to): array {
        $environments = $config['remote_environments'];
        if ($from === $to || !isset($environments[$from], $environments[$to])) {
            throw new RuntimeException('Source and destination must be distinct configured managed environments.');
        }
        $source = $environments[$from];
        $destination = $environments[$to];
        $sourceHost = strtolower(explode('@', $source['ssh']['host'], 2)[1]);
        $destinationHost = strtolower(explode('@', $destination['ssh']['host'], 2)[1]);
        if ($sourceHost === $destinationHost && $source['path'] === $destination['path']) {
            throw new RuntimeException('Source and destination resolve to the same managed site.');
        }
        $key = $from . '_to_' . $to;
        $templates = $config['sync_templates'];
        if ($to === 'production' && $key !== 'staging_to_production' && !array_key_exists($key, $templates)) {
            throw new RuntimeException('Production writes require an explicit pair-specific sync policy.');
        }
        if (array_key_exists($key, $templates)) {
            $raw = $templates[$key];
        } elseif (in_array($key, ['development_to_staging', 'staging_to_production'], true)) {
            $raw = ['theme' => true];
        } else {
            $raw = $templates['default'] ?? [];
        }
        $policy = ManagedEnvironmentConfig::policy($raw);
        $operations = [];
        foreach (['theme', 'files', 'plugins', 'uploads'] as $name) {
            if ($policy[$name] !== false) {
                $operations[] = $name;
            }
        }
        if ($policy['tables'] !== [] || $policy['options'] !== []) {
            $operations[] = 'db';
        }
        if ($operations === []) {
            throw new RuntimeException('The selected sync policy contains no operations.');
        }
        return compact('from', 'to', 'source', 'destination', 'policy', 'operations');
    }

    /**
     * Executes the selected existing script entry points with a managed payload.
     *
     * @param array $plan The validated sync plan.
     * @param array $flags The CLI execution flags.
     * @return void
     */
    public static function execute(array $plan, array $flags): void {
        $plan['flags'] = $flags;
        $payload = base64_encode(json_encode($plan, JSON_THROW_ON_ERROR));
        foreach ($plan['operations'] as $operation) {
            $script = $operation === 'files' ? 'sync-theme' : 'sync-' . $operation;
            $process = proc_open(
                ['env', 'MEROS_SYNC_MANAGED=1', 'bash', __DIR__ . '/bin/' . $script . '.sh', $payload, $operation],
                [0 => ['file', 'php://stdin', 'r'], 1 => ['file', 'php://stdout', 'w'], 2 => ['file', 'php://stderr', 'w']],
                $pipes
            );
            if (!is_resource($process) || proc_close($process) !== 0) {
                throw new RuntimeException('Managed ' . $operation . ' sync failed.');
            }
        }
    }
}
