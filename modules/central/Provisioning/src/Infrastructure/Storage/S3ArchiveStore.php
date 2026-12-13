<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Storage;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use Tenant\Postgres\ArchiveManifest;
use Tenant\Postgres\Contracts\Lifecycle\ArchiveStore;
use Tenant\Postgres\Exceptions\ArchiveUnverified;
use Throwable;

final readonly class S3ArchiveStore implements ArchiveStore
{
    /** @var list<string> */
    private const array MANIFEST_KEYS = [
        'exportId', 'operationId', 'resourceRef', 'incarnation',
        'routeRevision', 'recoveryGeneration', 'destinationRef', 'sha256', 'sizeBytes',
    ];

    private ArchiveStagingMount $staging;
    private PgDumpArchiveExporter $exporter;

    /** @param array<string, mixed> $config */
    public function __construct(
        private S3ObjectStore $objects,
        #[\SensitiveParameter] private array $config,
        ?ArchiveStagingMount $staging = null,
        ?PgDumpArchiveExporter $exporter = null,
    ) {
        $this->staging = $staging ?? new ArchiveStagingMount($config);
        $this->exporter = $exporter ?? new PgDumpArchiveExporter($config);
    }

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
        $route = $this->exporter->route($this->field($resource, 'cluster_id'), $database);
        $pgDump = $this->staging->executable('pg_dump');
        $tar = $this->staging->executable('tar');

        $this->exporter->assertBinding($route, $database, $binding);
        $this->put($key.'/intent.json', $this->canonical([
            'exportId' => $exportId, 'operationId' => $operationId, 'destinationRef' => $destinationRef, ...$binding,
        ]));

        $work = $this->staging->createWorkDirectory($exportId);
        try {
            $this->exporter->dump($pgDump, $work.'/dump', $database, $route);
            [$sha256, $size] = $this->exporter->streamTar($tar, $work, fn (int $index, string $part) => $this->put($key.'/part-'.$index, $part));
        } finally {
            $this->staging->remove($work);
        }

        $manifest = new ArchiveManifest(
            $exportId, $operationId, $binding['resourceRef'], $binding['incarnation'],
            $binding['routeRevision'], $binding['recoveryGeneration'], $destinationRef, $sha256, $size,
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
        if (!is_array($fields)
            || array_diff(self::MANIFEST_KEYS, array_keys($fields)) !== []
            || array_diff(array_keys($fields), self::MANIFEST_KEYS) !== []) {
            throw new ArchiveUnverified('Archive manifest schema is invalid.');
        }
        foreach (array_slice(self::MANIFEST_KEYS, 0, 8) as $stringKey) {
            if (!is_string($fields[$stringKey]) || $fields[$stringKey] === '') {
                throw new ArchiveUnverified('Archive manifest fields are invalid.');
            }
        }
        if (!is_int($fields['sizeBytes']) || $fields['sizeBytes'] < 1
            || preg_match('/\A[a-f0-9]{64}\z/', $fields['sha256']) !== 1
            || $fields['exportId'] !== $exportId
            || $fields['destinationRef'] !== ($this->config['destination_ref'] ?? null)) {
            throw new ArchiveUnverified('Archive manifest identity differs.');
        }

        return new ArchiveManifest(
            $fields['exportId'], $fields['operationId'], $fields['resourceRef'], $fields['incarnation'],
            $fields['routeRevision'], $fields['recoveryGeneration'], $fields['destinationRef'],
            $fields['sha256'], $fields['sizeBytes'],
        );
    }

    private function verifyBytes(ArchiveManifest $manifest): bool
    {
        if ($manifest->sizeBytes < 1) {
            return false;
        }
        $digest = hash_init('sha256');
        $remaining = $manifest->sizeBytes;
        $key = $this->key($manifest->exportId);
        for ($index = 0; $remaining > 0; $index++) {
            $part = $this->objects->get($key.'/part-'.$index);
            $size = strlen($part['body']);
            if ($part['status'] !== 200 || $size !== min(PgDumpArchiveExporter::PART_BYTES, $remaining)) {
                return false;
            }
            hash_update($digest, $part['body']);
            $remaining -= $size;
        }

        return hash_equals($manifest->sha256, hash_final($digest));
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
