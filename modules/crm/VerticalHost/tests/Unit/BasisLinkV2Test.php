<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Domain\Entities\BasisLink;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BasisLinkV2Test extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01940000-0000-7000-8000-000000000002';
    private const string TENANT_ORG_ID = 'org_01J00000000000000000000001';
    private const string SOURCE_ID = '01940000-0000-7000-8000-000000000020';
    private const string OPERATION_ID = '01940000-0000-7000-8000-000000000030';
    private const string LINK_ID = '01940000-0000-7000-8000-000000000090';
    private const string DOC_ID = 'doc_00000000000000000000000001';
    private const string C42B_Z287_BASIS_SHA = '0b5712fdc1c0b22dd780aeeb97c79e79029aa00c0cc3abdae655666d18878764';

    #[Test]
    public function computes_basis_key_sha256_matching_c42b_example(): void
    {
        $computed = BasisLink::computeBasisKeySha256(
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            tenantOrgId: self::TENANT_ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceKind: 'commerce.invoice',
            sourceId: self::SOURCE_ID,
            targetKind: 'commercial_invoice_draft',
            settlementPartId: 'P3',
        );

        self::assertSame(self::C42B_Z287_BASIS_SHA, $computed);
    }

    #[Test]
    public function accepts_verified_legacy_pair_with_typed_doc_id(): void
    {
        $now = new DateTimeImmutable('2026-12-26T12:00:00Z', new DateTimeZone('UTC'));
        $link = new BasisLink(
            id: self::LINK_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::TENANT_ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceKind: 'commerce.invoice',
            sourceId: self::SOURCE_ID,
            targetKind: 'commercial_invoice_draft',
            settlementPartId: 'P3',
            basisKeySha256: self::C42B_Z287_BASIS_SHA,
            targetDocId: self::DOC_ID,
            legacyExternalEntityId: '01950000-0000-7000-8000-00000000a001',
            cmdReceiptId: 'rcp_01J00000000000000000000001',
            snapshotRevision: 4,
            attemptKey: null,
            bodyDigestSha256: null,
            operationId: self::OPERATION_ID,
            linkState: 'reconciled',
            origin: 'legacy_backfill',
            evidenceRef: 'owner_attestation:z293-row1',
            isolationReason: null,
            ownerRole: 'Commerce+Bridges',
            legacyWriteFrozen: true,
            createdAt: $now,
            updatedAt: $now,
        );

        self::assertSame(self::DOC_ID, $link->targetDocId);
        self::assertSame('commerce.invoice:'.self::SOURCE_ID, $link->sourceEntityRef());
        self::assertTrue($link->legacyWriteFrozen);
    }

    #[Test]
    public function rejects_uuid_as_target_doc_id(): void
    {
        $now = new DateTimeImmutable('2026-12-26T12:00:00Z', new DateTimeZone('UTC'));
        $this->expectException(DomainProblem::class);
        new BasisLink(
            id: self::LINK_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::TENANT_ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceKind: 'commerce.invoice',
            sourceId: self::SOURCE_ID,
            targetKind: 'commercial_invoice_draft',
            settlementPartId: 'P3',
            basisKeySha256: self::C42B_Z287_BASIS_SHA,
            targetDocId: '01950000-0000-7000-8000-00000000a001',
            legacyExternalEntityId: null,
            cmdReceiptId: null,
            snapshotRevision: 1,
            attemptKey: null,
            bodyDigestSha256: null,
            operationId: self::OPERATION_ID,
            linkState: 'reconciled',
            origin: 'v2_command',
            evidenceRef: null,
            isolationReason: null,
            ownerRole: null,
            legacyWriteFrozen: true,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    #[Test]
    public function rejects_unverified_legacy_backfill_as_reconciled(): void
    {
        $now = new DateTimeImmutable('2026-12-26T12:00:00Z', new DateTimeZone('UTC'));
        $this->expectException(DomainProblem::class);
        new BasisLink(
            id: self::LINK_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::TENANT_ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceKind: 'commerce.invoice',
            sourceId: self::SOURCE_ID,
            targetKind: 'commercial_invoice_draft',
            settlementPartId: 'P3',
            basisKeySha256: self::C42B_Z287_BASIS_SHA,
            targetDocId: self::DOC_ID,
            legacyExternalEntityId: '01950000-0000-7000-8000-00000000a002',
            cmdReceiptId: null,
            snapshotRevision: 1,
            attemptKey: null,
            bodyDigestSha256: null,
            operationId: self::OPERATION_ID,
            linkState: 'reconciled',
            origin: 'legacy_backfill',
            evidenceRef: null,
            isolationReason: null,
            ownerRole: 'Commerce+Bridges',
            legacyWriteFrozen: true,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    #[Test]
    public function rejects_isolated_state_without_reason_or_owner(): void
    {
        $now = new DateTimeImmutable('2026-12-26T12:00:00Z', new DateTimeZone('UTC'));
        $this->expectException(DomainProblem::class);
        new BasisLink(
            id: self::LINK_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::TENANT_ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceKind: 'commerce.invoice',
            sourceId: self::SOURCE_ID,
            targetKind: 'commercial_invoice_draft',
            settlementPartId: 'P3',
            basisKeySha256: self::C42B_Z287_BASIS_SHA,
            targetDocId: null,
            legacyExternalEntityId: null,
            cmdReceiptId: null,
            snapshotRevision: null,
            attemptKey: null,
            bodyDigestSha256: null,
            operationId: self::OPERATION_ID,
            linkState: 'isolated_zero_targets',
            origin: 'legacy_backfill',
            evidenceRef: null,
            isolationReason: null,
            ownerRole: null,
            legacyWriteFrozen: false,
            createdAt: $now,
            updatedAt: $now,
        );
    }
}
