<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain\Entities;

use InvalidArgumentException;

/**
 * Immutable domain entity representing a published/draft Modular Tariff Catalog v2 version (`ADR-N20`).
 */
final readonly class CatalogVersion
{
    /** @var list<string> */
    public const array VALID_STATUSES = ['draft', 'published', 'archived'];

    public function __construct(
        public string $id,
        public int $versionNumber,
        public string $schemaVersion,
        public string $manifestSha256,
        public string $status,
        public ?string $publishedAt,
        public string $createdAt,
    ) {
        if ($versionNumber < 1) {
            throw new InvalidArgumentException('Catalog version_number must be >= 1.');
        }
        if ($schemaVersion !== '2.0') {
            throw new InvalidArgumentException(sprintf('Unsupported catalog schema_version "%s"; expected "2.0".', $schemaVersion));
        }
        if (preg_match('/\A[0-9a-f]{64}\z/', $manifestSha256) !== 1) {
            throw new InvalidArgumentException('Catalog manifest_sha256 must be a 64-character lowercase hex digest.');
        }
        if (!in_array($status, self::VALID_STATUSES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid catalog status "%s".', $status));
        }
    }

    /**
     * @param array{
     *     id: string,
     *     version_number: int,
     *     schema_version: string,
     *     manifest_sha256: string,
     *     status: string,
     *     published_at: ?string,
     *     created_at: string
     * } $record
     */
    public static function fromRecord(array $record): self
    {
        return new self(
            id: $record['id'],
            versionNumber: $record['version_number'],
            schemaVersion: $record['schema_version'],
            manifestSha256: $record['manifest_sha256'],
            status: $record['status'],
            publishedAt: $record['published_at'],
            createdAt: $record['created_at'],
        );
    }

    /**
     * @return array{
     *     id: string,
     *     version_number: int,
     *     schema_version: string,
     *     manifest_sha256: string,
     *     status: string,
     *     published_at: ?string,
     *     created_at: string
     * }
     */
    public function toRecord(): array
    {
        return [
            'id' => $this->id,
            'version_number' => $this->versionNumber,
            'schema_version' => $this->schemaVersion,
            'manifest_sha256' => $this->manifestSha256,
            'status' => $this->status,
            'published_at' => $this->publishedAt,
            'created_at' => $this->createdAt,
        ];
    }
}
