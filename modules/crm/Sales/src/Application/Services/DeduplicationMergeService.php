<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Services;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\DuplicateFinder;
use FlexCrm\Modules\Sales\Domain\Events\EntityMergedEvent;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Coordinates two-phase (`dry_run` + HITL) counterparty deduplication merge with strict ascending-UUID
 * `FOR NO KEY UPDATE` lock ordering to prevent deadlocks.
 */
final readonly class DeduplicationMergeService
{
    public function __construct(
        private DuplicateFinder $duplicates,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * @return array{
     *     dry_run: bool,
     *     entity_kind: string,
     *     source_id: string,
     *     target_id: string,
     *     lock_order_uuids: list<string>,
     *     dry_run_plan_digest: string,
     *     redirect_id: ?string,
     *     surviving_version: ?int,
     *     emitted_events: list<string>
     * }
     */
    #[\NoDiscard]
    public function executeMerge(
        string $entityKind,
        string $sourceId,
        string $targetId,
        bool $dryRun,
        ?string $dryRunPlanDigest,
        OperationContext $ctx,
    ): array {
        if ($ctx->activeCompanyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sales.active_company_required',
                detail: 'Merging entities requires an active company scope.',
            );
        }
        $companyId = $ctx->activeCompanyId->value;

        $normalizedKind = strtolower(trim($entityKind));
        if ($normalizedKind !== 'company' && $normalizedKind !== 'contact') {
            throw SalesProblems::invalidInput('Merge entity_kind must be company or contact.');
        }

        if ($sourceId === $targetId) {
            throw SalesProblems::fromCode('invalid_merge', 422, 'Source and target entity IDs must be distinct.');
        }

        $lockOrder = self::ascendingUuidOrder($sourceId, $targetId);
        $expectedDigest = $this->computePlanDigest($companyId, $normalizedKind, $sourceId, $targetId, $lockOrder);

        if ($dryRun) {
            return [
                'dry_run' => true,
                'entity_kind' => $normalizedKind,
                'source_id' => $sourceId,
                'target_id' => $targetId,
                'lock_order_uuids' => $lockOrder,
                'dry_run_plan_digest' => $expectedDigest,
                'redirect_id' => null,
                'surviving_version' => null,
                'emitted_events' => [],
            ];
        }

        if ($dryRunPlanDigest === null || trim($dryRunPlanDigest) === '' || ! hash_equals($expectedDigest, $dryRunPlanDigest)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sales.merge_dry_run_required',
                detail: 'Executing a merge requires a valid dry_run_plan_digest from a prior dry_run.',
                context: ['entity_kind' => $normalizedKind],
            );
        }

        $lockedPair = $this->duplicates->lockPairForMerge($companyId, $normalizedKind, $sourceId, $targetId);
        $sourceRow = $lockedPair[$sourceId] ?? null;
        $targetRow = $lockedPair[$targetId] ?? null;

        if ($sourceRow === null || $targetRow === null) {
            throw SalesProblems::fromCode('merge_entity_not_found', 404, 'Source or target counterparty does not exist.');
        }

        if (($sourceRow['merged_into_id'] ?? null) !== null || ($targetRow['merged_into_id'] ?? null) !== null) {
            throw SalesProblems::fromCode('already_merged', 409, 'One of the counterparties is already merged.');
        }

        $mergeOperationId = $ctx->operationId->value !== '' ? $ctx->operationId->value : UuidV7::generate();
        $survivingVersion = ((int) ($targetRow['version'] ?? 1)) + 1;

        $event = new EntityMergedEvent(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            entityKind: $normalizedKind,
            sourceId: $sourceId,
            targetId: $targetId,
            mergeOperationId: $mergeOperationId,
            survivingAclVersion: $survivingVersion,
        );

        $result = $this->duplicates->recordMergeRedirectAndArchiveSource(
            companyId: $companyId,
            entityKind: $normalizedKind,
            sourceId: $sourceId,
            targetId: $targetId,
            mergeOperationId: $mergeOperationId,
            actorUserId: $ctx->actorUserId->value,
            event: $event,
            ctx: $ctx,
        );

        return [
            'dry_run' => false,
            'entity_kind' => $normalizedKind,
            'source_id' => $sourceId,
            'target_id' => $targetId,
            'lock_order_uuids' => $lockOrder,
            'dry_run_plan_digest' => $expectedDigest,
            'redirect_id' => $result['redirect_id'],
            'surviving_version' => $result['surviving_version'],
            'emitted_events' => [
                EntityMergedEvent::CORE_EVENT_TYPE,
                EntityMergedEvent::SALES_EVENT_TYPE,
            ],
        ];
    }

    /**
     * @return list<string>
     */
    #[\NoDiscard]
    public static function ascendingUuidOrder(string $firstId, string $secondId): array
    {
        $a = strtolower($firstId);
        $b = strtolower($secondId);

        return strcmp($a, $b) <= 0 ? [$firstId, $secondId] : [$secondId, $firstId];
    }

    /**
     * @param list<string> $lockOrder
     */
    private function computePlanDigest(
        string $companyId,
        string $entityKind,
        string $sourceId,
        string $targetId,
        array $lockOrder,
    ): string {
        $canonical = $this->jcs->canonicalizeValue([
            'company_id' => $companyId,
            'entity_kind' => $entityKind,
            'source_id' => $sourceId,
            'target_id' => $targetId,
            'lock_order' => $lockOrder,
        ], true);

        return 'sha256:'.hash('sha256', $canonical);
    }
}
