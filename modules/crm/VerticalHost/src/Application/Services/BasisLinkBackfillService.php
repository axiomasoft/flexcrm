<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\BasisLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\BasisLink;

/**
 * C45c — Resumable, fail-closed backfill service migrating verified legacy UUID pairs
 * into `integration.aifina_basis_links_v2` without modifying already-reconciled links
 * or opening creation for isolated/ambiguous bases.
 */
final readonly class BasisLinkBackfillService
{
    public function __construct(
        private BasisLinkRepository $basisLinks,
    ) {}

    /**
     * @param list<array{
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
     * }> $items
     * @param Closure(array<string, mixed>): array{
     *   candidates: list<string>,
     *   evidence_ref: ?string,
     *   cmd_receipt_id?: ?string,
     *   owner_role?: ?string
     * } $witnessResolver
     * @param ?Closure(string, int, array<string, mixed>): void $onCheckpoint `(lastBasisKey, processedCount, rowResult)`
     * @param ?Closure(): DateTimeImmutable $clock
     * @return array{
     *   processed: int,
     *   inserted: int,
     *   skipped_existing: int,
     *   verified_reconciled: int,
     *   isolated_zero_targets: int,
     *   isolated_ambiguous_multiple: int,
     *   pending_intents_tail: int,
     *   ready_to_cutover: bool,
     *   last_basis_key: ?string,
     *   rows: list<array{
     *     basis_key_sha256: string,
     *     source_entity_ref: string,
     *     link_state: string,
     *     target_doc_id: ?string,
     *     inserted: bool,
     *     legacy_write_frozen: bool
     *   }>
     * }
     */
    #[\NoDiscard]
    public function run(
        string $accountId,
        string $companyId,
        array $items,
        Closure $witnessResolver,
        int $pendingIntentsTailCount = 0,
        ?string $resumeAfterBasisKey = null,
        ?Closure $onCheckpoint = null,
        ?Closure $clock = null,
    ): array {
        $now = ($clock !== null ? $clock() : new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));

        $processed = 0;
        $inserted = 0;
        $skippedExisting = 0;
        $verified = 0;
        $isolatedZero = 0;
        $isolatedAmb = 0;
        $hasOtherBlockingState = false;
        $lastKey = $resumeAfterBasisKey;
        $rows = [];
        $pastResume = $resumeAfterBasisKey === null;

        foreach ($items as $item) {
            $basisKey = BasisLink::computeBasisKeySha256(
                installationId: $item['installation_id'],
                environment: $item['environment'],
                accountId: $accountId,
                companyId: $companyId,
                tenantOrgId: $item['tenant_org_id'],
                externalSystem: $item['external_system'],
                sourceKind: $item['source_kind'],
                sourceId: $item['source_id'],
                targetKind: $item['target_kind'],
                settlementPartId: $item['settlement_part_id'],
            );

            if (! $pastResume) {
                $existingBeforeResume = $this->basisLinks->findByBasisKey($accountId, $companyId, $basisKey);
                if ($existingBeforeResume === null) {
                    $hasOtherBlockingState = true;
                } else {
                    switch ($existingBeforeResume->linkState) {
                        case 'reconciled':
                            ++$verified;
                            break;
                        case 'isolated_zero_targets':
                            ++$isolatedZero;
                            break;
                        case 'isolated_ambiguous_multiple':
                            ++$isolatedAmb;
                            break;
                        default:
                            $hasOtherBlockingState = true;
                            break;
                    }
                }

                if ($basisKey === $resumeAfterBasisKey) {
                    $pastResume = true;
                }

                continue;
            }

            // Never mutate an already-reconciled link on replay/resume.
            $existing = $this->basisLinks->findByBasisKey($accountId, $companyId, $basisKey);
            if ($existing !== null && $existing->linkState === 'reconciled') {
                ++$processed;
                ++$skippedExisting;
                ++$verified;
                $lastKey = $basisKey;
                $rowSummary = [
                    'basis_key_sha256' => $basisKey,
                    'source_entity_ref' => $existing->sourceEntityRef(),
                    'link_state' => $existing->linkState,
                    'target_doc_id' => $existing->targetDocId,
                    'inserted' => false,
                    'legacy_write_frozen' => $existing->legacyWriteFrozen,
                ];
                $rows[] = $rowSummary;
                if ($onCheckpoint !== null) {
                    $onCheckpoint($basisKey, $processed, $rowSummary);
                }

                continue;
            }

            $witness = $witnessResolver($item);
            $candidates = array_values(array_unique(array_filter(
                $witness['candidates'],
                static fn (string $c): bool => trim($c) !== '',
            )));
            $evidenceRef = isset($witness['evidence_ref']) && trim($witness['evidence_ref']) !== ''
                ? trim($witness['evidence_ref'])
                : null;
            $cmdReceiptId = isset($witness['cmd_receipt_id']) && trim($witness['cmd_receipt_id']) !== ''
                ? trim($witness['cmd_receipt_id'])
                : null;

            $targetDocId = null;
            $isolationReason = null;
            $ownerRole = $witness['owner_role'] ?? null;
            $legacyWriteFrozen = false;

            if (count($candidates) === 1 && $evidenceRef !== null) {
                $linkState = 'reconciled';
                $targetDocId = $candidates[0];
                $ownerRole ??= 'Commerce+Bridges';
                $legacyWriteFrozen = true;
            } elseif (count($candidates) === 0) {
                $linkState = 'isolated_zero_targets';
                $isolationReason = 'zero_verified_targets';
                $ownerRole ??= 'Accountant+Owner';
            } elseif (count($candidates) === 1) {
                // Single candidate without owner/system evidence is NOT verified!
                $linkState = 'isolated_zero_targets';
                $isolationReason = 'missing_verification_evidence';
                $ownerRole ??= 'Accountant+Owner';
            } else {
                $linkState = 'isolated_ambiguous_multiple';
                $isolationReason = 'ambiguous_multiple_targets';
                $ownerRole ??= 'Methodologist+Bridges';
            }

            $link = new BasisLink(
                id: UuidV7::generate(),
                accountId: $accountId,
                companyId: $companyId,
                installationId: $item['installation_id'],
                environment: $item['environment'],
                tenantOrgId: $item['tenant_org_id'],
                externalSystem: $item['external_system'],
                sourceKind: $item['source_kind'],
                sourceId: $item['source_id'],
                targetKind: $item['target_kind'],
                settlementPartId: $item['settlement_part_id'],
                basisKeySha256: $basisKey,
                targetDocId: $targetDocId,
                legacyExternalEntityId: $item['legacy_external_entity_id'],
                cmdReceiptId: $cmdReceiptId,
                snapshotRevision: $item['snapshot_revision'],
                attemptKey: null,
                bodyDigestSha256: null,
                operationId: $item['operation_id'],
                linkState: $linkState,
                origin: 'legacy_backfill',
                evidenceRef: $evidenceRef,
                isolationReason: $isolationReason,
                ownerRole: $ownerRole,
                legacyWriteFrozen: $legacyWriteFrozen,
                createdAt: $now,
                updatedAt: $now,
            );

            $outcome = $this->basisLinks->upsert($link);
            ++$processed;
            if ($outcome['inserted']) {
                ++$inserted;
            } else {
                ++$skippedExisting;
            }

            switch ($outcome['link_state']) {
                case 'reconciled':
                    ++$verified;
                    break;
                case 'isolated_zero_targets':
                    ++$isolatedZero;
                    break;
                case 'isolated_ambiguous_multiple':
                    ++$isolatedAmb;
                    break;
                default:
                    $hasOtherBlockingState = true;
                    break;
            }

            $lastKey = $basisKey;
            $rowSummary = [
                'basis_key_sha256' => $basisKey,
                'source_entity_ref' => $link->sourceEntityRef(),
                'link_state' => $outcome['link_state'],
                'target_doc_id' => $outcome['target_doc_id'],
                'inserted' => $outcome['inserted'],
                'legacy_write_frozen' => $outcome['legacy_write_frozen'],
            ];
            $rows[] = $rowSummary;

            if ($onCheckpoint !== null) {
                $onCheckpoint($basisKey, $processed, $rowSummary);
            }
        }

        $readyToCutover = $pastResume
            && $pendingIntentsTailCount === 0
            && $isolatedZero === 0
            && $isolatedAmb === 0
            && ! $hasOtherBlockingState;

        return [
            'processed' => $processed,
            'inserted' => $inserted,
            'skipped_existing' => $skippedExisting,
            'verified_reconciled' => $verified,
            'isolated_zero_targets' => $isolatedZero,
            'isolated_ambiguous_multiple' => $isolatedAmb,
            'pending_intents_tail' => $pendingIntentsTailCount,
            'ready_to_cutover' => $readyToCutover,
            'last_basis_key' => $lastKey,
            'rows' => $rows,
        ];
    }

    /**
     * Fail-closed gate: disputed/isolated/conflicted/unknown bases MUST NOT open creation.
     */
    #[\NoDiscard]
    public function canOpenCreationForBasis(string $accountId, string $companyId, string $basisKeySha256): bool
    {
        $existing = $this->basisLinks->findByBasisKey($accountId, $companyId, $basisKeySha256);
        if ($existing === null) {
            return true;
        }

        return ! in_array($existing->linkState, [
            'isolated_zero_targets',
            'isolated_ambiguous_multiple',
            'conflict',
            'unknown',
            'in_flight',
            'reconciled',
        ], true);
    }
}
