<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Tests\Unit;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\AuthoritativeInvoiceLine;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\AuthoritativeInvoiceSnapshot;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\AuthoritativeInvoiceSnapshotSource;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\CommerceDraftBasisResolver;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\CommerceFinanceDocumentBridge;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/testing/tests/bootstrap.php';
require_once $repoRoot.'/apps/crm/vendor/autoload.php';
foreach ([
    '/modules/crm/Commerce/src/Infrastructure/AiFina/AuthoritativeInvoiceLine.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/AuthoritativeInvoiceSnapshot.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/AuthoritativeInvoiceSnapshotSource.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/ResolvedDraftBasis.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/CommerceDraftBasisResolver.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/CommerceFinanceDocumentBridge.php',
] as $rel) {
    require_once $repoRoot.$rel;
}

final class CommerceDraftBasisResolverTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01940000-0000-7000-8000-000000000002';
    private const string FOREIGN_COMPANY_ID = '01940000-0000-7000-8000-000000000099';
    private const string COUNTERPARTY_ID = '01940000-0000-7000-8000-000000000003';
    private const string DEAL_ID = '01940000-0000-7000-8000-000000000012';
    private const string INVOICE_X_ID = '01940000-0000-7000-8000-000000000020';
    private const string INVOICE_B_ID = '01940000-0000-7000-8000-000000000021';
    private const string OP_ID = '01940000-0000-7000-8000-000000000030';
    private const string ORG_ID = 'org_01J00000000000000000000001';
    private const string DIR_ID = 'dir_01J00000000000000000000006';

    public function testResolvesZ287CommandAndEventSnapshotsToExactC42bContractVectors(): void
    {
        $examples = $this->loadExamples();
        $expectedCmd = $examples['positive']['Z287_command_X_rev4_P3'];
        $expectedEvt = $examples['positive']['Z287_full_event_X_rev4_P3'];

        $source = $this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'command'),
        ]);
        $bridge = new CommerceFinanceDocumentBridge(static function (EventEnvelope $env): void {});

        $resolvedCmd = $bridge->resolveDraftBasis(
            source: $source,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            dealId: self::DEAL_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceInvoiceId: self::INVOICE_X_ID,
            settlementPartId: 'P3',
            requestedRevision: 4,
            operationId: self::OP_ID,
            expectedLeaderMode: 'command',
        );

        self::assertSame($expectedCmd['basisKeySha256'], $resolvedCmd->basisKeySha256);
        self::assertSame($expectedCmd['attempt']['attemptKey'], $resolvedCmd->attemptKey);
        self::assertSame($expectedCmd['attempt']['bodyDigestSha256'], $resolvedCmd->bodyDigestSha256);
        self::assertEquals($expectedCmd, $resolvedCmd->toV2PayloadArray());

        // Event leader with explicit delegation yields identical B, k4, and h4
        $eventSource = $this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'event', delegationRef: 'del-evt-01'),
        ]);
        $resolvedEvt = $bridge->resolveDraftBasis(
            source: $eventSource,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            dealId: self::DEAL_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceInvoiceId: self::INVOICE_X_ID,
            settlementPartId: 'P3',
            requestedRevision: 4,
            operationId: self::OP_ID,
            expectedLeaderMode: 'event',
        );

        self::assertSame($resolvedCmd->basisKeySha256, $resolvedEvt->basisKeySha256);
        self::assertSame($resolvedCmd->attemptKey, $resolvedEvt->attemptKey);
        self::assertSame($resolvedCmd->bodyDigestSha256, $resolvedEvt->bodyDigestSha256);
        self::assertSame($expectedEvt['basisKeySha256'], $resolvedEvt->basisKeySha256);
        self::assertSame($expectedEvt['attempt']['bodyDigestSha256'], $resolvedEvt->bodyDigestSha256);
    }

    public function testMissingRev4WhenRev5ExistsNeverSelectsLatest(): void
    {
        $source = $this->inMemorySource([
            $this->makeSnapshot(revision: 5, line2Minor: 24050, leaderMode: 'command'),
        ]);
        $resolver = new CommerceDraftBasisResolver();

        try {
            $_ = $resolver->resolveExactRevision(
                source: $source,
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                dealId: self::DEAL_ID,
                installationId: 'inst-cloud-01',
                environment: 'cloud',
                tenantOrgId: self::ORG_ID,
                externalSystem: 'EXT_DEALS',
                sourceInvoiceId: self::INVOICE_X_ID,
                settlementPartId: 'P3',
                requestedRevision: 4,
                operationId: self::OP_ID,
            );
            self::fail('Expected commerce.snapshot_revision_missing');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.snapshot_revision_missing', $e->errorCode);
            self::assertSame(422, $e->httpStatus());
            self::assertSame([5], $e->context['available_revisions'] ?? null);
        }
    }

    public function testMutatedLineBetweenDisplayAndConfirmationRequiresRecomparison(): void
    {
        $resolver = new CommerceDraftBasisResolver();
        $displaySource = $this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'command'),
        ]);
        $displayed = $resolver->resolveExactRevision(
            source: $displaySource,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            dealId: self::DEAL_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceInvoiceId: self::INVOICE_X_ID,
            settlementPartId: 'P3',
            requestedRevision: 4,
            operationId: self::OP_ID,
            expectedLeaderMode: 'command',
        );

        // Line 2 mutated from 24050 to 23550 (total 34050 -> 33550) before confirmation
        $mutatedSource = $this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 23550, leaderMode: 'command'),
        ]);

        try {
            $_ = $resolver->confirmSnapshot(
                source: $mutatedSource,
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                dealId: self::DEAL_ID,
                installationId: 'inst-cloud-01',
                environment: 'cloud',
                tenantOrgId: self::ORG_ID,
                externalSystem: 'EXT_DEALS',
                sourceInvoiceId: self::INVOICE_X_ID,
                settlementPartId: 'P3',
                requestedRevision: 4,
                operationId: self::OP_ID,
                expectedBodyDigestSha256: $displayed->bodyDigestSha256,
                expectedLeaderMode: 'command',
            );
            self::fail('Expected commerce.snapshot_digest_mismatch');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.snapshot_digest_mismatch', $e->errorCode);
            self::assertSame(409, $e->httpStatus());
            self::assertTrue($e->context['requires_recomparison'] ?? false);
            self::assertSame($displayed->bodyDigestSha256, $e->context['expected_body_digest_sha256'] ?? null);
            self::assertNotSame($displayed->bodyDigestSha256, $e->context['authoritative_body_digest_sha256'] ?? null);
        }
    }

    public function testForgedBasisKeyFromExistingInvoiceBAndForgedAttemptKeyAreRejected(): void
    {
        $resolver = new CommerceDraftBasisResolver();
        $source = $this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'command'),
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'command', sourceInvoiceId: self::INVOICE_B_ID),
        ]);
        $invoiceB = $resolver->resolveExactRevision(
            source: $source,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            dealId: self::DEAL_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceInvoiceId: self::INVOICE_B_ID,
            settlementPartId: 'P3',
            requestedRevision: 4,
            operationId: self::OP_ID,
        );
        $invoiceX = $resolver->resolveExactRevision(
            source: $source,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            dealId: self::DEAL_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceInvoiceId: self::INVOICE_X_ID,
            settlementPartId: 'P3',
            requestedRevision: 4,
            operationId: self::OP_ID,
        );

        try {
            $_ = $resolver->confirmSnapshot(
                source: $source,
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                dealId: self::DEAL_ID,
                installationId: 'inst-cloud-01',
                environment: 'cloud',
                tenantOrgId: self::ORG_ID,
                externalSystem: 'EXT_DEALS',
                sourceInvoiceId: self::INVOICE_X_ID,
                settlementPartId: 'P3',
                requestedRevision: 4,
                operationId: self::OP_ID,
                expectedBodyDigestSha256: $invoiceX->bodyDigestSha256,
                expectedLeaderMode: 'command',
                presentedBasisKeySha256: $invoiceB->basisKeySha256,
            );
            self::fail('Expected commerce.basis_key_mismatch');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.basis_key_mismatch', $e->errorCode);
            self::assertSame(409, $e->httpStatus());
        }

        try {
            $_ = $resolver->confirmSnapshot(
                source: $source,
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                dealId: self::DEAL_ID,
                installationId: 'inst-cloud-01',
                environment: 'cloud',
                tenantOrgId: self::ORG_ID,
                externalSystem: 'EXT_DEALS',
                sourceInvoiceId: self::INVOICE_X_ID,
                settlementPartId: 'P3',
                requestedRevision: 4,
                operationId: self::OP_ID,
                expectedBodyDigestSha256: $invoiceX->bodyDigestSha256,
                expectedLeaderMode: 'command',
                presentedAttemptKey: $invoiceB->attemptKey,
            );
            self::fail('Expected commerce.attempt_key_mismatch');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.attempt_key_mismatch', $e->errorCode);
            self::assertSame(409, $e->httpStatus());
        }
    }

    public function testZ291ConflictOnSameK4Revision5AndDistinctBasisForP4(): void
    {
        $resolver = new CommerceDraftBasisResolver();
        $source = $this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'command'),
            $this->makeSnapshot(revision: 5, line2Minor: 24050, leaderMode: 'command'),
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'command', settlementPartId: 'P4'),
        ]);

        $rev4 = $resolver->resolveExactRevision($source, self::ACCOUNT_ID, self::COMPANY_ID, self::DEAL_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', self::INVOICE_X_ID, 'P3', 4, self::OP_ID);
        $rev5 = $resolver->resolveExactRevision($source, self::ACCOUNT_ID, self::COMPANY_ID, self::DEAL_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', self::INVOICE_X_ID, 'P3', 5, self::OP_ID);
        $part4 = $resolver->resolveExactRevision($source, self::ACCOUNT_ID, self::COMPANY_ID, self::DEAL_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', self::INVOICE_X_ID, 'P4', 4, self::OP_ID);

        // Same k4 with different existing h4 -> 409 conflict
        try {
            $_ = $resolver->confirmSnapshot(
                source: $source,
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                dealId: self::DEAL_ID,
                installationId: 'inst-cloud-01',
                environment: 'cloud',
                tenantOrgId: self::ORG_ID,
                externalSystem: 'EXT_DEALS',
                sourceInvoiceId: self::INVOICE_X_ID,
                settlementPartId: 'P3',
                requestedRevision: 4,
                operationId: self::OP_ID,
                expectedBodyDigestSha256: $rev4->bodyDigestSha256,
                expectedLeaderMode: 'command',
                existingAttemptKey: $rev4->attemptKey,
                existingBodyDigestSha256: str_repeat('f', 64),
                existingSnapshotRevision: 4,
            );
            self::fail('Expected commerce.attempt_payload_conflict');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.attempt_payload_conflict', $e->errorCode);
            self::assertSame(409, $e->httpStatus());
        }

        // Rev 5 on occupied basis B -> requires author comparison
        try {
            $_ = $resolver->confirmSnapshot(
                source: $source,
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                dealId: self::DEAL_ID,
                installationId: 'inst-cloud-01',
                environment: 'cloud',
                tenantOrgId: self::ORG_ID,
                externalSystem: 'EXT_DEALS',
                sourceInvoiceId: self::INVOICE_X_ID,
                settlementPartId: 'P3',
                requestedRevision: 5,
                operationId: self::OP_ID,
                expectedBodyDigestSha256: $rev5->bodyDigestSha256,
                expectedLeaderMode: 'command',
                existingAttemptKey: $rev4->attemptKey,
                existingBodyDigestSha256: $rev4->bodyDigestSha256,
                existingSnapshotRevision: 4,
            );
            self::fail('Expected commerce.basis_revision_requires_comparison');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.basis_revision_requires_comparison', $e->errorCode);
            self::assertSame(409, $e->httpStatus());
            self::assertSame(4, $e->context['existing_snapshot_revision'] ?? null);
            self::assertSame(5, $e->context['requested_snapshot_revision'] ?? null);
        }

        // Distinct settlement part P4 yields distinct basis Y and confirms cleanly
        self::assertNotSame($rev4->basisKeySha256, $part4->basisKeySha256);
        self::assertNotSame($rev4->attemptKey, $part4->attemptKey);
        $confirmedP4 = $resolver->confirmSnapshot(
            source: $source,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            dealId: self::DEAL_ID,
            installationId: 'inst-cloud-01',
            environment: 'cloud',
            tenantOrgId: self::ORG_ID,
            externalSystem: 'EXT_DEALS',
            sourceInvoiceId: self::INVOICE_X_ID,
            settlementPartId: 'P4',
            requestedRevision: 4,
            operationId: self::OP_ID,
            expectedBodyDigestSha256: $part4->bodyDigestSha256,
            expectedLeaderMode: 'command',
        );
        self::assertSame($part4->basisKeySha256, $confirmedP4->basisKeySha256);
    }

    public function testRejectsNullDealIdUpd503MissingDelegationForeignCompanyAndBadMode(): void
    {
        $resolver = new CommerceDraftBasisResolver();
        $source = $this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'event', delegationRef: null),
        ]);

        // dealId = null -> 422
        try {
            $_ = $resolver->resolveExactRevision($source, self::ACCOUNT_ID, self::COMPANY_ID, null, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', self::INVOICE_X_ID, 'P3', 4, self::OP_ID);
            self::fail('Expected commerce.snapshot_deal_missing');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.snapshot_deal_missing', $e->errorCode);
        }

        // UPD_503 -> 422
        try {
            $_ = $resolver->resolveExactRevision($source, self::ACCOUNT_ID, self::COMPANY_ID, self::DEAL_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', self::INVOICE_X_ID, 'P3', 4, self::OP_ID, null, 'UPD_503');
            self::fail('Expected commerce.unapproved_target_kind');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.unapproved_target_kind', $e->errorCode);
        }

        // event mode without delegation -> 403
        try {
            $_ = $resolver->resolveExactRevision($source, self::ACCOUNT_ID, self::COMPANY_ID, self::DEAL_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', self::INVOICE_X_ID, 'P3', 4, self::OP_ID, 'event');
            self::fail('Expected commerce.event_delegation_required');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.event_delegation_required', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        // mode mismatch -> 409
        try {
            $_ = $resolver->resolveExactRevision($source, self::ACCOUNT_ID, self::COMPANY_ID, self::DEAL_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', self::INVOICE_X_ID, 'P3', 4, self::OP_ID, 'command');
            self::fail('Expected commerce.leader_mode_mismatch');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.leader_mode_mismatch', $e->errorCode);
            self::assertSame(409, $e->httpStatus());
        }

        // unspecified mode -> 403
        $noModeSource = $this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: null),
        ]);
        try {
            $_ = $resolver->resolveExactRevision($noModeSource, self::ACCOUNT_ID, self::COMPANY_ID, self::DEAL_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', self::INVOICE_X_ID, 'P3', 4, self::OP_ID);
            self::fail('Expected commerce.leader_mode_unspecified');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.leader_mode_unspecified', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        // foreign company scope -> 403
        $foreignSource = $this->inMemorySource([
            $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'command', companyId: self::FOREIGN_COMPANY_ID),
        ]);
        $mismatch = $this->makeSnapshot(revision: 4, line2Minor: 24050, leaderMode: 'command', companyId: self::FOREIGN_COMPANY_ID);
        try {
            $_ = $resolver->buildFromSnapshot($mismatch, self::ACCOUNT_ID, self::COMPANY_ID, self::DEAL_ID, 'inst-cloud-01', 'cloud', self::ORG_ID, 'EXT_DEALS', self::INVOICE_X_ID, 'P3', 4, self::OP_ID);
            self::fail('Expected commerce.snapshot_scope_mismatch');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.snapshot_scope_mismatch', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }
        unset($foreignSource);
    }

    public function testExactFixed6ToScaled11Conversion(): void
    {
        self::assertSame('0', AuthoritativeInvoiceLine::scaleFixed6To11('0.000000'));
        self::assertSame('100000000000', AuthoritativeInvoiceLine::scaleFixed6To11('1.000000'));
        self::assertSame('1234567800000', AuthoritativeInvoiceLine::scaleFixed6To11('12.345678'));
        self::assertSame('-100000', AuthoritativeInvoiceLine::scaleFixed6To11('-0.000001'));

        $this->expectException(DomainProblem::class);
        $_ = AuthoritativeInvoiceLine::scaleFixed6To11('1.23');
    }

    private function makeSnapshot(
        int $revision,
        int $line2Minor,
        ?string $leaderMode,
        ?string $delegationRef = null,
        string $sourceInvoiceId = self::INVOICE_X_ID,
        string $settlementPartId = 'P3',
        string $companyId = self::COMPANY_ID,
    ): AuthoritativeInvoiceSnapshot {
        $total = 10000 + $line2Minor;

        return new AuthoritativeInvoiceSnapshot(
            accountId: self::ACCOUNT_ID,
            companyId: $companyId,
            dealId: self::DEAL_ID,
            sourceInvoiceId: $sourceInvoiceId,
            sourceNumber: 'INV-X',
            settlementPartId: $settlementPartId,
            snapshotRevision: $revision,
            economicDate: '2026-12-20',
            directionId: self::DIR_ID,
            accountingDirection: 'receivable_sale',
            counterpartyEntityRef: 'sales.company:'.self::COUNTERPARTY_ID,
            counterpartyInn: '7707083893',
            counterpartyKpp: '770801001',
            currency: 'RUB',
            totalNetMinor: $total,
            totalVatMinor: 0,
            totalGrossMinor: $total,
            lines: [
                new AuthoritativeInvoiceLine(1, 'SKU-A', 'Line 1', '796', '1.000000', 10000, 0, 1, 'vat_0', 'HALF_UP', 10000, 0, 10000, 'RUB'),
                new AuthoritativeInvoiceLine(2, 'SKU-B', 'Line 2', '796', '1.000000', $line2Minor, 0, 1, 'vat_0', 'HALF_UP', $line2Minor, 0, $line2Minor, 'RUB'),
            ],
            leaderMode: $leaderMode,
            delegationRef: $delegationRef,
        );
    }

    /**
     * @param list<AuthoritativeInvoiceSnapshot> $snapshots
     */
    private function inMemorySource(array $snapshots): AuthoritativeInvoiceSnapshotSource
    {
        return new class($snapshots) implements AuthoritativeInvoiceSnapshotSource {
            /** @param list<AuthoritativeInvoiceSnapshot> $snapshots */
            public function __construct(private array $snapshots) {}

            public function findExactRevision(string $accountId, string $companyId, string $sourceInvoiceId, string $settlementPartId, int $revision): ?AuthoritativeInvoiceSnapshot
            {
                foreach ($this->snapshots as $s) {
                    if (
                        $s->accountId === $accountId
                        && $s->companyId === $companyId
                        && $s->sourceInvoiceId === $sourceInvoiceId
                        && $s->settlementPartId === $settlementPartId
                        && $s->snapshotRevision === $revision
                    ) {
                        return $s;
                    }
                }

                return null;
            }

            public function listAvailableRevisions(string $accountId, string $companyId, string $sourceInvoiceId, string $settlementPartId): array
            {
                $revs = [];
                foreach ($this->snapshots as $s) {
                    if (
                        $s->accountId === $accountId
                        && $s->companyId === $companyId
                        && $s->sourceInvoiceId === $sourceInvoiceId
                        && $s->settlementPartId === $settlementPartId
                    ) {
                        $revs[] = $s->snapshotRevision;
                    }
                }
                sort($revs);

                return $revs;
            }
        };
    }

    /**
     * @return array{positive: array<string, array<string, mixed>>}
     */
    private function loadExamples(): array
    {
        $raw = (string) file_get_contents(dirname(__DIR__, 5).'/contracts/crm/aifina/commerce-invoice-draft.v2.examples.json');
        /** @var array{positive: array<string, array<string, mixed>>} $decoded */
        $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
