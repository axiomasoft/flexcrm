<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Migrations;

use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Domain\Migrations\ManifestValidator;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ConsoleDirectPdoHelper;
use RuntimeException;

/** Runs consecutive migrations of each tenant cell under its own Composer lock and Laravel configuration. */
final readonly class TemplateMigrationWorkers
{
    public function __construct(
        private string $workspaceRoot,
        private string $manifestPath,
        private string $host,
        private string $port,
        private string $sslmode,
    ) {}

    /** @param array<string, mixed> $manifest */
    public function apply(string $database, array $manifest): int
    {
        $validator = new ManifestValidator();
        $cells = array_flip(ClusterRoleCatalog::TENANT_ROLE_PREFIXES);
        $batches = [];
        foreach ($manifest['migrations'] as $entry) {
            $contour = $validator->contourForCell($manifest, $entry['cell']);
            $cell = $cells[$contour];
            $last = array_key_last($batches);
            if ($last !== null && $batches[$last]['cell'] === $cell) {
                $batches[$last]['last'] = $entry['seq'];
            } else {
                $batches[] = ['cell' => $cell, 'first' => $entry['seq'], 'last' => $entry['seq']];
            }
        }
        $manifestHash = hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR));
        $applied = 0;
        foreach ($batches as $batch) {
            $role = ClusterRoleCatalog::TENANT_ROLE_PREFIXES[$batch['cell']].'_migrator';
            $applied += $this->run($database, $batch, $role, $manifestHash);
        }

        return $applied;
    }

    /** @param array{cell: string, first: int, last: int} $batch */
    private function run(string $database, array $batch, string $role, string $manifestHash): int
    {
        $password = ConsoleDirectPdoHelper::requireEnv('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
        $input = json_encode(['password' => $password, 'manifest' => $this->manifestPath, 'hash' => $manifestHash] + $batch, JSON_THROW_ON_ERROR);
        $env = ['DB_HOST' => $this->host, 'DB_PORT' => $this->port, 'DB_SSLMODE' => $this->sslmode, 'DB_DATABASE' => $database, 'DB_USERNAME' => $role];
        // Both the project ini and its base image expand their memory setting at process startup.
        $effectiveLimit = (string) ini_get('memory_limit');
        $env['PHP_MEMORY_LIMIT'] = getenv('PHP_MEMORY_LIMIT') ?: $effectiveLimit;
        $env['FLEXCRM_PHP_MEMORY_LIMIT'] = getenv('FLEXCRM_PHP_MEMORY_LIMIT') ?: $effectiveLimit;
        foreach (['APP_ENV', 'PHPRC', 'PHP_INI_SCAN_DIR', 'PGSSLROOTCERT', 'FLEXCRM_TEST_RUN_ID', 'FLEXCRM_TEST_ALLOWED_DB_HOSTS'] as $key) {
            $value = getenv($key);
            if ($value !== false) {
                $env[$key] = $value;
            }
        }
        $process = proc_open([PHP_BINARY, $this->workspaceRoot.'/modules/central/Provisioning/bin/apply-template-migrations.php'], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1],
        ], $pipes, $this->workspaceRoot, $env);
        if (!is_resource($process)) {
            throw new RuntimeException("Cannot start template migration worker for {$batch['cell']}.");
        }
        try {
            if (fwrite($pipes[0], $input) !== strlen($input)) {
                throw new RuntimeException('Cannot send the migration range to the worker.');
            }
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $status = proc_close($process);
        }
        if ($status !== 0 || !is_string($output) || !ctype_digit(trim($output))) {
            $detail = substr(str_replace($password, '[redacted]', (string) $output), 0, 2048);
            throw new RuntimeException("Template migration worker {$batch['cell']} [{$batch['first']}..{$batch['last']}] failed: ".$detail);
        }

        return (int) trim($output);
    }
}
