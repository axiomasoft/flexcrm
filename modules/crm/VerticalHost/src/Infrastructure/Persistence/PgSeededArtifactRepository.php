<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeInterface;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SeededArtifactRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\SeededArtifact;
use Illuminate\Database\ConnectionInterface;

final readonly class PgSeededArtifactRepository implements SeededArtifactRepository
{
    public function __construct(
        private ConnectionInterface $db,
    ) {}

    #[\NoDiscard]
    public function listByInstalledApp(string $accountId, string $installedAppId): array
    {
        $rows = $this->db->select(<<<'SQL'
            SELECT id, account_id, installed_app_id, artifact_kind, artifact_key,
                   target_entity_ref, vendor_version, vendor_payload_sha256,
                   current_payload_sha256, synced_at
              FROM mod.seeded_artifacts
             WHERE account_id = ? AND installed_app_id = ?
             ORDER BY artifact_kind ASC, artifact_key ASC
            SQL, [$accountId, $installedAppId]);

        $out = [];
        foreach ($rows as $rawRow) {
            $row = (array) $rawRow;
            $artifact = new SeededArtifact(
                id: (string) ($row['id'] ?? ''),
                accountId: (string) ($row['account_id'] ?? ''),
                installedAppId: (string) ($row['installed_app_id'] ?? ''),
                artifactKind: (string) ($row['artifact_kind'] ?? ''),
                artifactKey: (string) ($row['artifact_key'] ?? ''),
                targetEntityRef: isset($row['target_entity_ref']) && is_string($row['target_entity_ref'])
                    ? $row['target_entity_ref']
                    : null,
                vendorVersion: (string) ($row['vendor_version'] ?? ''),
                vendorPayloadSha256: trim((string) ($row['vendor_payload_sha256'] ?? '')),
                currentPayloadSha256: trim((string) ($row['current_payload_sha256'] ?? '')),
                syncedAt: new DateTimeImmutable((string) ($row['synced_at'] ?? 'now')),
            );
            $out[$artifact->artifactKind.':'.$artifact->artifactKey] = $artifact;
        }

        return $out;
    }

    public function upsert(SeededArtifact $artifact): void
    {
        $this->db->statement(<<<'SQL'
            INSERT INTO mod.seeded_artifacts (
                id, account_id, installed_app_id, artifact_kind, artifact_key,
                target_entity_ref, vendor_version, vendor_payload_sha256,
                current_payload_sha256, synced_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (account_id, installed_app_id, artifact_kind, artifact_key) DO UPDATE SET
                target_entity_ref = EXCLUDED.target_entity_ref,
                vendor_version = EXCLUDED.vendor_version,
                vendor_payload_sha256 = EXCLUDED.vendor_payload_sha256,
                current_payload_sha256 = EXCLUDED.current_payload_sha256,
                synced_at = EXCLUDED.synced_at
            SQL, [
            $artifact->id,
            $artifact->accountId,
            $artifact->installedAppId,
            $artifact->artifactKind,
            $artifact->artifactKey,
            $artifact->targetEntityRef,
            $artifact->vendorVersion,
            $artifact->vendorPayloadSha256,
            $artifact->currentPayloadSha256,
            $artifact->syncedAt->format(DateTimeInterface::ATOM),
        ]);
    }
}
