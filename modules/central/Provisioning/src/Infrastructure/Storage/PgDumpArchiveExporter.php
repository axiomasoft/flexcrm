<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Storage;

use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use PDO;
use Pdo\Pgsql;
use Tenant\Postgres\Exceptions\ArchiveUnverified;

/**
 * Verifies tenant database binding and streams directory-format `pg_dump` + `tar` archive parts.
 */
final readonly class PgDumpArchiveExporter
{
    public const int PART_BYTES = 8 * 1024 * 1024;
    private const int MAX_STDERR_BYTES = 4096;

    /** @param array<string, mixed> $config */
    public function __construct(#[\SensitiveParameter] private array $config) {}

    /** @return array<string, string> */
    public function route(string $clusterId, string $database): array
    {
        $routes = $this->config['clusters'] ?? '';
        if (!is_string($routes)
            || preg_match('/\Aacc_[0-9a-f]{16,32}(?:_sim_[0-9a-f]{8})?\z/', $database) !== 1) {
            throw new ArchiveUnverified('Archive target route is invalid.');
        }
        $clusters = json_decode((new JcsCanonicalizer())->canonicalize($routes, zeroFloat: true), true, flags: JSON_THROW_ON_ERROR);
        $route = $clusters[$clusterId] ?? null;
        $host = $route['host'] ?? null;
        $port = $route['port'] ?? null;
        $password = $route['password'] ?? null;
        $sslmode = $route['sslmode'] ?? 'verify-full';
        if (!is_string($host) || preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9.-]*\z/', $host) !== 1
            || (!is_int($port) && !is_string($port)) || preg_match('/\A[0-9]{1,5}\z/', (string) $port) !== 1
            || (int) $port < 1 || (int) $port > 65535 || !is_string($password) || $password === '' || str_contains($password, "\0")
            || !in_array($sslmode, ['verify-full', 'verify-ca', 'require'], true)) {
            throw new ArchiveUnverified('Direct archive route is unavailable.');
        }

        return ['host' => $host, 'port' => (string) $port, 'password' => $password, 'sslmode' => $sslmode];
    }

    /**
     * @param  array<string, string>  $route
     * @param  array<string, string>  $binding
     */
    public function assertBinding(array $route, string $database, array $binding): void
    {
        $pdo = new PDO(
            'pgsql:host='.$route['host'].';port='.$route['port'].';dbname='.$database.';sslmode='.$route['sslmode'].';connect_timeout=10',
            'flexcrm_archiver',
            $route['password'],
            [Pgsql::ATTR_DISABLE_PREPARES => true, PDO::ATTR_PERSISTENT => false, PDO::ATTR_EMULATE_PREPARES => false],
        );
        PostgresIdentity::verify($pdo, $database, 'flexcrm_archiver', restricted: true);
        $marker = $pdo->query(<<<'SQL'
            SELECT singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation
              FROM public.tenant_binding
             LIMIT 2
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        if (count($marker) !== 1
            || !ClusterRoleCatalog::asBool($marker[0]['singleton'] ?? null)
            || $marker[0]['protocol'] !== 'tenant.binding/1'
            || $marker[0]['owner_id'] !== 'tenant-postgres'
            || $marker[0]['resource_ref'] !== $binding['resourceRef']
            || $marker[0]['incarnation'] !== $binding['incarnation']
            || $marker[0]['recovery_generation'] !== $binding['recoveryGeneration']) {
            throw new ArchiveUnverified('Archive target tenant binding differs.');
        }
    }

    /** @param array<string, string> $route */
    public function dump(string $pgDump, string $directory, string $database, array $route): void
    {
        $environment = [
            'PGHOST' => $route['host'],
            'PGPORT' => $route['port'],
            'PGPASSWORD' => $route['password'],
            'PGSSLMODE' => $route['sslmode'],
            'PGCONNECT_TIMEOUT' => '10',
        ];
        $process = proc_open(
            [$pgDump, '-U', 'flexcrm_archiver', '-Fd', '--compress=zstd:3', '--no-owner', '--no-privileges',
                '--no-password', '--file', $directory, '--dbname', $database],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: $environment,
        );
        if (!is_resource($process)) {
            throw new ArchiveUnverified('Directory-format pg_dump failed.');
        }
        try {
            $stderr = self::readBoundedStderr($pipes[2]);
        } finally {
            fclose($pipes[2]);
            $status = proc_close($process);
        }
        if ($status !== 0) {
            throw new ArchiveUnverified('Directory-format pg_dump failed'.($stderr !== '' ? ': '.$stderr : '.'));
        }
    }

    /**
     * @param  callable(int, string): void  $uploadPart
     * @return array{string, int}
     */
    public function streamTar(string $tar, string $directory, callable $uploadPart): array
    {
        // Concatenate part-0, part-1, ... to recover the tar and unpack the dump directory.
        $process = proc_open(
            [$tar, '-C', $directory, '-cf', '-', 'dump'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: [],
        );
        if (!is_resource($process)) {
            throw new ArchiveUnverified('Could not stream PostgreSQL archive directory.');
        }
        stream_set_blocking($pipes[2], false);
        $digest = hash_init('sha256');
        $size = 0;
        $index = 0;
        $finished = false;
        $stderr = '';
        try {
            while (!feof($pipes[1])) {
                $part = stream_get_contents($pipes[1], self::PART_BYTES);
                if ($part === false || ($part === '' && !feof($pipes[1]))) {
                    throw new ArchiveUnverified('Archive stream failed.');
                }
                if ($part !== '') {
                    $uploadPart($index++, $part);
                    hash_update($digest, $part);
                    $size += strlen($part);
                }
            }
            $finished = true;
            stream_set_blocking($pipes[2], true);
            $stderr = self::readBoundedStderr($pipes[2]);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (!$finished) {
                proc_terminate($process);
            }
            $status = proc_close($process);
        }
        if ($status !== 0 || $size < 1) {
            throw new ArchiveUnverified('Archive stream did not complete'.($stderr !== '' ? ': '.$stderr : '.'));
        }

        return [hash_final($digest), $size];
    }

    /** @param resource $stream */
    private static function readBoundedStderr($stream): string
    {
        $raw = stream_get_contents($stream, self::MAX_STDERR_BYTES);
        if (!is_string($raw)) {
            return '';
        }

        return trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $raw) ?? '');
    }
}
