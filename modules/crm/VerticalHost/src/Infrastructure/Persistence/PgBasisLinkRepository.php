<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\BasisLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\BasisLink;
use Illuminate\Database\ConnectionInterface;

final readonly class PgBasisLinkRepository implements BasisLinkRepository
{
    public function __construct(
        private ConnectionInterface $db,
    ) {}

    #[\NoDiscard]
    public function upsert(BasisLink $link): array
    {
        $rows = $this->db->select(
            <<<'SQL'
                SELECT * FROM integration.aifina_upsert_basis_link_v2(
                    ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::uuid, ?, ?, ?, ?, ?::uuid, ?, ?, ?, ?, ?, ?::boolean, ?::timestamptz
                )
                SQL,
            [
                $link->id,
                $link->accountId,
                $link->companyId,
                $link->installationId,
                $link->environment,
                $link->tenantOrgId,
                $link->externalSystem,
                $link->sourceKind,
                $link->sourceId,
                $link->targetKind,
                $link->settlementPartId,
                $link->basisKeySha256,
                $link->targetDocId,
                $link->legacyExternalEntityId,
                $link->cmdReceiptId,
                $link->snapshotRevision,
                $link->attemptKey,
                $link->bodyDigestSha256,
                $link->operationId,
                $link->linkState,
                $link->origin,
                $link->evidenceRef,
                $link->isolationReason,
                $link->ownerRole,
                $link->legacyWriteFrozen ? 'true' : 'false',
                $link->updatedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            ],
        );

        $first = (array) ($rows[0] ?? []);

        return [
            'link_id' => (string) ($first['link_id'] ?? $link->id),
            'inserted' => (bool) ($first['inserted'] ?? false),
            'link_state' => (string) ($first['link_state'] ?? $link->linkState),
            'target_doc_id' => isset($first['target_doc_id']) && is_string($first['target_doc_id']) ? $first['target_doc_id'] : null,
            'legacy_write_frozen' => (bool) ($first['legacy_write_frozen'] ?? $link->legacyWriteFrozen),
        ];
    }

    #[\NoDiscard]
    public function findByBasisKey(string $accountId, string $companyId, string $basisKeySha256): ?BasisLink
    {
        $rows = $this->db->select(
            'SELECT * FROM integration.aifina_find_basis_link_by_key_v2(?::uuid, ?::uuid, ?)',
            [$accountId, $companyId, $basisKeySha256],
        );

        if ($rows === []) {
            return null;
        }

        return $this->hydrateRow((array) $rows[0]);
    }

    #[\NoDiscard]
    public function findBySource(string $accountId, string $companyId, string $sourceKind, string $sourceId): array
    {
        $rows = $this->db->select(
            'SELECT * FROM integration.aifina_find_basis_links_by_source_v2(?::uuid, ?::uuid, ?, ?)',
            [$accountId, $companyId, $sourceKind, $sourceId],
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateRow((array) $row);
        }

        return $out;
    }

    #[\NoDiscard]
    public function findByLegacyExternalEntityId(string $accountId, string $companyId, string $legacyExternalEntityId): array
    {
        $rows = $this->db->select(
            'SELECT * FROM integration.aifina_find_basis_link_by_legacy_uuid_v2(?::uuid, ?::uuid, ?::uuid)',
            [$accountId, $companyId, $legacyExternalEntityId],
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateRow((array) $row);
        }

        return $out;
    }

    #[\NoDiscard]
    public function isLegacyWriteFrozen(string $accountId, string $companyId, string $sourceKind, string $sourceId): bool
    {
        $rows = $this->db->select(
            'SELECT integration.aifina_is_legacy_write_frozen_v2(?::uuid, ?::uuid, ?, ?) AS frozen',
            [$accountId, $companyId, $sourceKind, $sourceId],
        );

        $first = (array) ($rows[0] ?? []);

        return (bool) ($first['frozen'] ?? false);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateRow(array $row): BasisLink
    {
        $legacyId = $row['legacy_external_entity_id'] ?? null;
        $targetDocId = $row['target_doc_id'] ?? null;
        $cmdReceiptId = $row['cmd_receipt_id'] ?? null;
        $attemptKey = $row['attempt_key'] ?? null;
        $bodyDigest = $row['body_digest_sha256'] ?? null;
        $evidenceRef = $row['evidence_ref'] ?? null;
        $isolationReason = $row['isolation_reason'] ?? null;
        $ownerRole = $row['owner_role'] ?? null;
        $snapshotRevision = $row['snapshot_revision'] ?? null;

        return new BasisLink(
            id: (string) ($row['id'] ?? ''),
            accountId: (string) ($row['account_id'] ?? ''),
            companyId: (string) ($row['company_id'] ?? ''),
            installationId: (string) ($row['installation_id'] ?? ''),
            environment: (string) ($row['environment'] ?? ''),
            tenantOrgId: (string) ($row['tenant_org_id'] ?? ''),
            externalSystem: (string) ($row['external_system'] ?? ''),
            sourceKind: (string) ($row['source_kind'] ?? ''),
            sourceId: (string) ($row['source_id'] ?? ''),
            targetKind: (string) ($row['target_kind'] ?? ''),
            settlementPartId: (string) ($row['settlement_part_id'] ?? ''),
            basisKeySha256: trim((string) ($row['basis_key_sha256'] ?? '')),
            targetDocId: is_string($targetDocId) && $targetDocId !== '' ? $targetDocId : null,
            legacyExternalEntityId: is_string($legacyId) && $legacyId !== '' ? $legacyId : null,
            cmdReceiptId: is_string($cmdReceiptId) && $cmdReceiptId !== '' ? $cmdReceiptId : null,
            snapshotRevision: $snapshotRevision !== null ? (int) $snapshotRevision : null,
            attemptKey: is_string($attemptKey) && $attemptKey !== '' ? trim($attemptKey) : null,
            bodyDigestSha256: is_string($bodyDigest) && $bodyDigest !== '' ? trim($bodyDigest) : null,
            operationId: (string) ($row['operation_id'] ?? ''),
            linkState: (string) ($row['link_state'] ?? 'ready'),
            origin: (string) ($row['origin'] ?? 'v2_command'),
            evidenceRef: is_string($evidenceRef) && $evidenceRef !== '' ? $evidenceRef : null,
            isolationReason: is_string($isolationReason) && $isolationReason !== '' ? $isolationReason : null,
            ownerRole: is_string($ownerRole) && $ownerRole !== '' ? $ownerRole : null,
            legacyWriteFrozen: (bool) ($row['legacy_write_frozen'] ?? false),
            createdAt: new DateTimeImmutable((string) ($row['created_at'] ?? 'now'), new DateTimeZone('UTC')),
            updatedAt: new DateTimeImmutable((string) ($row['updated_at'] ?? 'now'), new DateTimeZone('UTC')),
        );
    }
}
