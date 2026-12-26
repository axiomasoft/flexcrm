<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\VerticalHost\Application\Services\BasisLinkBackfillService;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\BasisLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\BasisLink;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BasisLinkBackfillServiceTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01940000-0000-7000-8000-000000000002';
    private const string TENANT_ORG_ID = 'org_01J00000000000000000000001';
    private const string DOC_1 = 'doc_00000000000000000000000001';
    private const string DOC_2 = 'doc_00000000000000000000000002';
    private const string DOC_3 = 'doc_00000000000000000000000003';

    #[Test]
    public function interrupts_resumes_idempotently_and_blocks_creation_on_isolated_rows(): void
    {
        $repo = $this->inMemoryRepo();
        $service = new BasisLinkBackfillService($repo);
        $clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-26T12:00:00Z', new DateTimeZone('UTC'));

        $items = [
            $this->item('01940000-0000-7000-8000-000000001001', '01950000-0000-7000-8000-00000000a001', '01940000-0000-7000-8000-000000000101'),
            $this->item('01940000-0000-7000-8000-000000001002', '01950000-0000-7000-8000-00000000a002', '01940000-0000-7000-8000-000000000102'),
            $this->item('01940000-0000-7000-8000-000000001003', '01950000-0000-7000-8000-00000000a003', '01940000-0000-7000-8000-000000000103'),
        ];

        $witness = static fn (array $item): array => match ($item['source_id']) {
            '01940000-0000-7000-8000-000000001001' => [
                'candidates' => [self::DOC_1],
                'evidence_ref' => 'owner_attestation:z293-row1',
                'cmd_receipt_id' => 'rcp_01J00000000000000000000001',
            ],
            '01940000-0000-7000-8000-000000001002' => [
                'candidates' => [],
                'evidence_ref' => null,
            ],
            default => [
                'candidates' => [self::DOC_2, self::DOC_3],
                'evidence_ref' => null,
            ],
        };

        // Pass 1: interrupt after committing row 1
        $checkpoint = null;
        try {
            $_ = $service->run(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                items: $items,
                witnessResolver: $witness,
                pendingIntentsTailCount: 1,
                onCheckpoint: static function (string $key, int $count) use (&$checkpoint): void {
                    $checkpoint = $key;
                    if ($count === 1) {
                        throw new RuntimeException('simulated crash after row 1');
                    }
                },
                clock: $clock,
            );
            self::fail('Expected simulated crash after row 1');
        } catch (RuntimeException) {
            self::assertNotNull($checkpoint);
        }

        // Pass 2: replay full range (without resume offset) -> row 1 untouched, rows 2 & 3 isolated
        $res2 = $service->run(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            items: $items,
            witnessResolver: static function (array $item) use ($witness): array {
                // Even if witness later tries to change row 1, already-reconciled link must NOT be modified!
                if ($item['source_id'] === '01940000-0000-7000-8000-000000001001') {
                    return ['candidates' => [self::DOC_3], 'evidence_ref' => 'tampered'];
                }

                return $witness($item);
            },
            pendingIntentsTailCount: 1,
            clock: $clock,
        );

        self::assertSame(3, $res2['processed']);
        self::assertSame(2, $res2['inserted']);
        self::assertSame(1, $res2['skipped_existing']);
        self::assertSame(1, $res2['verified_reconciled']);
        self::assertSame(1, $res2['isolated_zero_targets']);
        self::assertSame(1, $res2['isolated_ambiguous_multiple']);
        self::assertSame(1, $res2['pending_intents_tail']);
        self::assertFalse($res2['ready_to_cutover']);
        self::assertSame(self::DOC_1, $res2['rows'][0]['target_doc_id']);
        self::assertTrue($res2['rows'][0]['legacy_write_frozen']);

        // Disputed rows and reconciled row must NOT open creation
        self::assertFalse($service->canOpenCreationForBasis(self::ACCOUNT_ID, self::COMPANY_ID, $res2['rows'][0]['basis_key_sha256']));
        self::assertFalse($service->canOpenCreationForBasis(self::ACCOUNT_ID, self::COMPANY_ID, $res2['rows'][1]['basis_key_sha256']));
        self::assertFalse($service->canOpenCreationForBasis(self::ACCOUNT_ID, self::COMPANY_ID, $res2['rows'][2]['basis_key_sha256']));

        // Pass 3: resume strictly after checkpoint returns remaining 2 items skipped idempotently
        $res3 = $service->run(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            items: $items,
            witnessResolver: $witness,
            pendingIntentsTailCount: 0,
            resumeAfterBasisKey: $checkpoint,
            clock: $clock,
        );
        self::assertSame(2, $res3['processed']);
        self::assertSame(0, $res3['inserted']);
        self::assertSame(2, $res3['skipped_existing']);
        self::assertFalse($res3['ready_to_cutover']);
    }

    #[Test]
    public function single_candidate_without_evidence_is_isolated(): void
    {
        $repo = $this->inMemoryRepo();
        $service = new BasisLinkBackfillService($repo);
        $res = $service->run(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            items: [$this->item('01940000-0000-7000-8000-000000002001', null, '01940000-0000-7000-8000-000000000201')],
            witnessResolver: static fn (): array => ['candidates' => [self::DOC_1], 'evidence_ref' => null],
        );

        self::assertSame(0, $res['verified_reconciled']);
        self::assertSame(1, $res['isolated_zero_targets']);
        self::assertNull($res['rows'][0]['target_doc_id']);
        self::assertFalse($res['rows'][0]['legacy_write_frozen']);
        self::assertFalse($res['ready_to_cutover']);
    }

    /**
     * @return array{
     *   installation_id: string,
     *   environment: string,
     *   tenant_org_id: string,
     *   external_system: string,
     *   source_kind: string,
     *   source_id: string,
     *   target_kind: string,
     *   settlement_part_id: string,
     *   legacy_external_entity_id: ?string,
     *   operation_id: string,
     *   snapshot_revision: ?int
     * }
     */
    private function item(string $sourceId, ?string $legacyUuid, string $opId): array
    {
        return [
            'installation_id' => 'inst-cloud-01',
            'environment' => 'cloud',
            'tenant_org_id' => self::TENANT_ORG_ID,
            'external_system' => 'EXT_DEALS',
            'source_kind' => 'commerce.invoice',
            'source_id' => $sourceId,
            'target_kind' => 'commercial_invoice_draft',
            'settlement_part_id' => 'P3',
            'legacy_external_entity_id' => $legacyUuid,
            'operation_id' => $opId,
            'snapshot_revision' => 4,
        ];
    }

    private function inMemoryRepo(): BasisLinkRepository
    {
        return new class implements BasisLinkRepository
        {
            /** @var array<string, BasisLink> */
            private array $rows = [];

            public function upsert(BasisLink $link): array
            {
                $k = $link->accountId.'|'.$link->companyId.'|'.$link->basisKeySha256;
                if (isset($this->rows[$k])) {
                    $existing = $this->rows[$k];

                    return [
                        'link_id' => $existing->id,
                        'inserted' => false,
                        'link_state' => $existing->linkState,
                        'target_doc_id' => $existing->targetDocId,
                        'legacy_write_frozen' => $existing->legacyWriteFrozen,
                    ];
                }
                $this->rows[$k] = $link;

                return [
                    'link_id' => $link->id,
                    'inserted' => true,
                    'link_state' => $link->linkState,
                    'target_doc_id' => $link->targetDocId,
                    'legacy_write_frozen' => $link->legacyWriteFrozen,
                ];
            }

            public function findByBasisKey(string $accountId, string $companyId, string $basisKeySha256): ?BasisLink
            {
                return $this->rows[$accountId.'|'.$companyId.'|'.$basisKeySha256] ?? null;
            }

            public function findBySource(string $accountId, string $companyId, string $sourceKind, string $sourceId): array
            {
                return array_values(array_filter(
                    $this->rows,
                    static fn (BasisLink $b): bool => $b->accountId === $accountId && $b->companyId === $companyId && $b->sourceKind === $sourceKind && $b->sourceId === $sourceId,
                ));
            }

            public function findByLegacyExternalEntityId(string $accountId, string $companyId, string $legacyExternalEntityId): array
            {
                return array_values(array_filter(
                    $this->rows,
                    static fn (BasisLink $b): bool => $b->accountId === $accountId && $b->companyId === $companyId && $b->legacyExternalEntityId === $legacyExternalEntityId,
                ));
            }

            public function isLegacyWriteFrozen(string $accountId, string $companyId, string $sourceKind, string $sourceId): bool
            {
                foreach ($this->findBySource($accountId, $companyId, $sourceKind, $sourceId) as $b) {
                    if ($b->legacyWriteFrozen) {
                        return true;
                    }
                }

                return false;
            }
        };
    }
}
