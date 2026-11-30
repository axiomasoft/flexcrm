<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Storage;

use FilesystemIterator;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Tenant\Exceptions\ArchiveUnverified;
use Tenant\Postgres\ArchiveManifest;
use Tenant\Postgres\Contracts\Lifecycle\ArchiveStore;
use Throwable;

final readonly class S3ArchiveStore implements ArchiveStore
{
    private const int PART_BYTES = 8 * 1024 * 1024;

    /** @param array<string, mixed> $config */
    public function __construct(private S3ObjectStore $objects, #[\SensitiveParameter] private array $config) {}

    public function write(object $resource, string $operationId, string $exportId, string $destinationRef): ArchiveManifest
    {
        $this->objects->refuseInsideTransaction();
        $key = $this->key($exportId);
        if ($destinationRef !== ($this->config['destination_ref'] ?? null)) {
            throw new ArchiveUnverified('Unknown archive destination.');
        }

        $binding = [
            'resourceRef' => $this->field($resource, 'resource_ref'),
            'incarnation' => $this->field($resource, 'incarnation'),
            'routeRevision' => $this->field($resource, 'route_revision'),
            'recoveryGeneration' => $this->field($resource, 'recovery_generation'),
        ];
        $database = $this->field($resource, 'database_name');
        $route = $this->route($this->field($resource, 'cluster_id'), $database);
        $work = $this->stagingMount().'/'.$exportId.'-'.bin2hex(random_bytes(8));
        $pgDump = $this->executable('pg_dump');
        $tar = $this->executable('tar');

        $this->assertBinding($route, $database, $binding);
        $this->put($key.'/intent.json', $this->canonical([
            'exportId' => $exportId,
            'operationId' => $operationId,
            'destinationRef' => $destinationRef,
            ...$binding,
        ]));

        if (!mkdir($work, 0700)) {
            throw new ArchiveUnverified('Archive staging directory is unavailable.');
        }
        try {
            $this->dump($pgDump, $work.'/dump', $database, $route);
            [$sha256, $size] = $this->uploadTar($tar, $work, $key);
        } finally {
            $this->removeStaging($work);
        }

        $manifest = new ArchiveManifest(
            $exportId,
            $operationId,
            $binding['resourceRef'],
            $binding['incarnation'],
            $binding['routeRevision'],
            $binding['recoveryGeneration'],
            $destinationRef,
            $sha256,
            $size,
        );
        if (!$this->verifyBytes($manifest)) {
            throw new ArchiveUnverified('Stored archive SHA-256 or length differs.');
        }

        // This conditional write is the durable commit used by recover().
        $this->put($key.'/manifest.json', $this->canonical(get_object_vars($manifest)));

        return $manifest;
    }

    public function verify(ArchiveManifest $manifest): bool
    {
        $this->objects->refuseInsideTransaction();
        try {
            $stored = $this->manifest($manifest->exportId);

            return $stored !== null && get_object_vars($stored) === get_object_vars($manifest) && $this->verifyBytes($stored);
        } catch (Throwable) {
            return false;
        }
    }

    public function recover(string $exportId): ?ArchiveManifest
    {
        $this->objects->refuseInsideTransaction();
        $manifest = $this->manifest($exportId);

        return $manifest !== null && $this->verifyBytes($manifest) ? $manifest : null;
    }

    private function manifest(string $exportId): ?ArchiveManifest
    {
        $reply = $this->objects->get($this->key($exportId).'/manifest.json');
        if ($reply['status'] === 404) {
            return null;
        }
        if ($reply['status'] !== 200) {
            throw new ArchiveUnverified('Archive manifest is unavailable.');
        }
        $json = (new JcsCanonicalizer())->canonicalize($reply['body'], zeroFloat: true);
        $fields = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($fields) || ($fields['exportId'] ?? null) !== $exportId
            || ($fields['destinationRef'] ?? null) !== ($this->config['destination_ref'] ?? null)) {
            throw new ArchiveUnverified('Archive manifest identity differs.');
        }

        return new ArchiveManifest(...$fields);
    }

    private function verifyBytes(ArchiveManifest $manifest): bool
    {
        $digest = hash_init('sha256');
        $remaining = $manifest->sizeBytes;
        $key = $this->key($manifest->exportId);
        for ($index = 0; $remaining > 0; $index++) {
            $part = $this->objects->get($key.'/part-'.$index);
            $size = strlen($part['body']);
            if ($part['status'] !== 200 || $size !== min(self::PART_BYTES, $remaining)) {
                return false;
            }
            hash_update($digest, $part['body']);
            $remaining -= $size;
        }

        return hash_equals($manifest->sha256, hash_final($digest));
    }

    /** @param array<string, string> $route */
    private function dump(string $pgDump, string $directory, string $database, array $route): void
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
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['redirect', 1]],
            $pipes,
            env_vars: $environment,
        );
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new ArchiveUnverified('Directory-format pg_dump failed.');
        }
    }

    /** @return array{string, int} */
    private function uploadTar(string $tar, string $directory, string $key): array
    {
        // Concatenate part-0, part-1, ... to recover the tar and unpack the dump directory.
        $process = proc_open(
            [$tar, '-C', $directory, '-cf', '-', 'dump'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            env_vars: [],
        );
        if (!is_resource($process)) {
            throw new ArchiveUnverified('Could not stream PostgreSQL archive directory.');
        }
        $digest = hash_init('sha256');
        $size = 0;
        $index = 0;
        $finished = false;
        try {
            while (!feof($pipes[1])) {
                $part = stream_get_contents($pipes[1], self::PART_BYTES);
                if ($part === false || ($part === '' && !feof($pipes[1]))) {
                    throw new ArchiveUnverified('Archive stream failed.');
                }
                if ($part !== '') {
                    $this->put($key.'/part-'.$index++, $part);
                    hash_update($digest, $part);
                    $size += strlen($part);
                }
            }
            $finished = true;
        } finally {
            fclose($pipes[1]);
            if (!$finished) {
                proc_terminate($process);
            }
            $status = proc_close($process);
        }
        if ($status !== 0 || $size < 1) {
            throw new ArchiveUnverified('Archive stream did not complete.');
        }

        return [hash_final($digest), $size];
    }

    /** @return array<string, string> */
    private function route(string $clusterId, string $database): array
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
     * @param array<string, string> $route
     * @param array<string, string> $binding
     */
    private function assertBinding(array $route, string $database, array $binding): void
    {
        $pdo = new PDO(
            'pgsql:host='.$route['host'].';port='.$route['port'].';dbname='.$database.';sslmode='.$route['sslmode'].';connect_timeout=10',
            'flexcrm_archiver',
            $route['password'],
            [\Pdo\Pgsql::ATTR_DISABLE_PREPARES => true, PDO::ATTR_PERSISTENT => false, PDO::ATTR_EMULATE_PREPARES => false],
        );
        PostgresIdentity::verify($pdo, $database, 'flexcrm_archiver', restricted: true);
        $marker = $pdo->query(<<<'SQL'
            SELECT singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation
              FROM public.tenant_binding
             LIMIT 2
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        if ($marker !== [[
            'singleton' => true,
            'protocol' => 'tenant.binding/1',
            'owner_id' => 'tenant-postgres',
            'resource_ref' => $binding['resourceRef'],
            'incarnation' => $binding['incarnation'],
            'recovery_generation' => $binding['recoveryGeneration'],
        ]]) {
            throw new ArchiveUnverified('Archive target tenant binding differs.');
        }
    }

    private function stagingMount(): string
    {
        $path = $this->config['staging_mount'] ?? null;
        $mounts = @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES);
        if (!is_string($path) || $path !== realpath($path) || !is_dir($path) || !is_writable($path) || $mounts === false) {
            throw new ArchiveUnverified('Archive staging requires a private network mount.');
        }
        $permissions = fileperms($path);
        if ($permissions === false || ($permissions & 0077) !== 0) {
            throw new ArchiveUnverified('Archive staging requires a private network mount.');
        }
        $type = null;
        foreach ($mounts as $mount) {
            [$location, $filesystem] = explode(' - ', $mount, 2);
            if (stripcslashes(explode(' ', $location)[4]) === $path) {
                $type = explode(' ', $filesystem)[0];
            }
        }
        if (!in_array($type, ['nfs', 'nfs4', 'cifs', 'ceph'], true)) {
            throw new ArchiveUnverified('Archive staging must be mounted off-node.');
        }

        return $path;
    }

    private function removeStaging(string $directory): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $removed = $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            if (!$removed) {
                throw new ArchiveUnverified('Could not clean up off-node archive staging.');
            }
        }
        if (!rmdir($directory)) {
            throw new ArchiveUnverified('Could not remove off-node archive staging directory.');
        }
    }

    private function executable(string $key): string
    {
        $path = $this->config[$key] ?? null;
        if (!is_string($path) || !str_starts_with($path, '/') || !is_file($path) || !is_executable($path)) {
            throw new RuntimeException('Archive executable is unavailable.');
        }

        return $path;
    }

    private function field(object $resource, string $key): string
    {
        $value = $resource->{$key} ?? null;
        if (!is_string($value) || $value === '') {
            throw new ArchiveUnverified('Archive resource identity is incomplete.');
        }

        return $value;
    }

    private function key(string $exportId): string
    {
        if (preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $exportId) !== 1) {
            throw new ArchiveUnverified('Invalid original export ID.');
        }

        return 'exports/'.$exportId;
    }

    private function put(string $key, string $body): void
    {
        if ($this->objects->put($key, $body) !== 200) {
            throw new ArchiveUnverified('Conditional archive write failed. Reconcile the original export.');
        }
    }

    /** @param array<string, mixed> $value */
    private function canonical(array $value): string
    {
        return (new JcsCanonicalizer())->canonicalize(
            json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), zeroFloat: true,
        );
    }
}
