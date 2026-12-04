<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\ExternalEntityLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\ExternalEntityLink;
use Illuminate\Database\ConnectionInterface;

final readonly class PgExternalEntityLinkRepository implements ExternalEntityLinkRepository
{
    public function __construct(
        private ConnectionInterface $db,
    ) {}

    #[\NoDiscard]
    public function upsert(ExternalEntityLink $link): ExternalEntityLink
    {
        $_ = $this->db->select(
            <<<'SQL'
                SELECT * FROM integration.aifina_upsert_entity_link_v1(
                    ?::uuid,
                    ?::uuid,
                    ?::uuid,
                    ?,
                    ?::uuid,
                    ?,
                    ?::date,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?::uuid,
                    ?::timestamptz
                )
                SQL,
            [
                $link->id,
                $link->accountId,
                $link->companyId,
                $link->externalEntityType,
                $link->externalEntityId,
                $link->externalDocNumber,
                $link->externalDocDate,
                $link->externalStatus,
                $link->localEntityRef,
                $link->linkRole,
                $link->accountingAccountCode,
                $link->totalNetMinor,
                $link->totalVatMinor,
                $link->totalGrossMinor,
                $link->currency,
                $link->lastOperationId,
                $link->lastSyncedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            ],
        );

        return $link;
    }

    #[\NoDiscard]
    public function findByLocalEntityRef(string $accountId, string $companyId, string $localEntityRef): array
    {
        $rows = $this->db->select(
            'SELECT * FROM integration.aifina_find_entity_links_by_local_ref_v1(?::uuid, ?::uuid, ?)',
            [$accountId, $companyId, $localEntityRef],
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateRow((array) $row);
        }

        return $out;
    }

    #[\NoDiscard]
    public function findByExternalEntityRefs(string $accountId, array $visibleCompanyIds, array $externalEntityRefs): array
    {
        if ($visibleCompanyIds === [] || $externalEntityRefs === []) {
            return [];
        }

        $normalizedRefs = array_values(array_unique(array_map(
            static fn (string $ref): string => str_starts_with($ref, 'urn:flex:entity:')
                ? substr($ref, strlen('urn:flex:entity:'))
                : $ref,
            $externalEntityRefs,
        )));

        $companiesJson = json_encode(array_values($visibleCompanyIds), JSON_THROW_ON_ERROR);
        $refsJson = json_encode($normalizedRefs, JSON_THROW_ON_ERROR);

        $rows = $this->db->select(
            'SELECT * FROM integration.aifina_find_entity_links_by_ext_refs_v1(?::uuid, ?::jsonb, ?::jsonb)',
            [$accountId, $companiesJson, $refsJson],
        );

        $byRef = [];
        foreach ($rows as $row) {
            $entity = $this->hydrateRow((array) $row);
            $refKey = $entity->externalEntityRef();
            if (! isset($byRef[$refKey])) {
                $byRef[$refKey] = $entity;
            }
        }

        return $byRef;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateRow(array $row): ExternalEntityLink
    {
        return new ExternalEntityLink(
            id: (string) ($row['id'] ?? ''),
            accountId: (string) ($row['account_id'] ?? ''),
            companyId: (string) ($row['company_id'] ?? ''),
            externalEntityType: (string) ($row['external_entity_type'] ?? ''),
            externalEntityId: (string) ($row['external_entity_id'] ?? ''),
            externalDocNumber: (string) ($row['external_doc_number'] ?? ''),
            externalDocDate: (string) ($row['external_doc_date'] ?? ''),
            externalStatus: (string) ($row['external_status'] ?? 'posted'),
            localEntityRef: (string) ($row['local_entity_ref'] ?? ''),
            linkRole: (string) ($row['link_role'] ?? 'primary_source'),
            accountingAccountCode: isset($row['accounting_account_code']) && is_string($row['accounting_account_code'])
                ? $row['accounting_account_code']
                : null,
            totalNetMinor: (int) ($row['total_net_minor'] ?? 0),
            totalVatMinor: (int) ($row['total_vat_minor'] ?? 0),
            totalGrossMinor: (int) ($row['total_gross_minor'] ?? 0),
            currency: (string) ($row['currency'] ?? 'RUB'),
            lastOperationId: (string) ($row['last_operation_id'] ?? ''),
            lastSyncedAt: new DateTimeImmutable((string) ($row['last_synced_at'] ?? 'now'), new DateTimeZone('UTC')),
        );
    }
}
