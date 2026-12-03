<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Merge\Services;

use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Sales\Application\Company\Services\CrmRecordAccess;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\EntityMergeRepository;
use FlexCrm\Modules\Sales\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Sales\Contracts\MergeEventPublisher;
use FlexCrm\Modules\Sales\Contracts\RecordType;

final readonly class EntityMergeService
{
    public function __construct(
        private AccessPipeline $access,
        private CrmRecordAccess $records,
        private EntityMergeRepository $merges,
        private MergeEventPublisher $events,
        private LocalEntityCapPort $quotas,
        private ?IdempotencyRepository $idempotency = null,
    ) {}

    /** @param array{key: string, hash: string}|null $idempotency */
    public function merge(RecordType $type, string $survivorId, string $victimId, ?array $idempotency = null): void
    {
        if (!in_array($type, [RecordType::Company, RecordType::Contact], true) || $survivorId === $victimId) {
            throw SalesProblems::fromCode('invalid_merge', 422, 'Select two different CRM records of the same type.');
        }
        $canReplay = $idempotency !== null && $this->idempotency !== null;
        $survivor = $this->records->snapshot($type, $survivorId, includeArchived: $canReplay);
        $victim = $this->records->snapshot($type, $victimId, includeArchived: $canReplay);
        $edit = $this->records->prepare($type, 'edit', [], $survivor, []);
        $delete = $this->records->prepare($type, 'delete', [], $victim, []);
        if ($survivor['company_id'] !== $edit->companyId || $victim['company_id'] !== $edit->companyId) {
            throw CrmRecordAccess::missing();
        }
        $hasArchivedRecord = isset($survivor['archived_at']) || isset($victim['archived_at']);
        $metric = $type === RecordType::Contact && !$hasArchivedRecord ? $type->quota() : null;
        $cap = $metric === null ? null : $this->quotas->prepare($edit->accountId, 'crm.contact.archive', $metric, $edit->policyEpoch);

        $this->access->execute($edit, function () use ($edit, $delete, $type, $survivor, $victim, $cap, $metric, $hasArchivedRecord, $idempotency): void {
            $this->access->execute($delete, static fn (): null => null);
            $scope = 'crm.'.$type->value.'.merge';
            if ($idempotency !== null && $this->idempotency !== null) {
                $replay = $this->idempotency->begin($edit->companyId, $scope, $idempotency['key'], $idempotency['hash']);
                if ($replay !== null) {
                    return;
                }
            }
            if ($hasArchivedRecord) {
                throw CrmRecordAccess::missing();
            }
            $current = $this->merges->lockPair($type, $edit->companyId, $survivor['id'], $victim['id']);
            if (($current[$survivor['id']] ?? null) !== $survivor || ($current[$victim['id']] ?? null) !== $victim
                || $survivor['merged_into_id'] !== null || $victim['merged_into_id'] !== null) {
                throw SalesProblems::fromCode('merge_conflict', 409, 'One of the selected records changed.', true);
            }
            if ($cap !== null && $metric !== null) {
                $cap->assertAndIncrement($edit->companyId, $metric, -1);
            }
            $version = $this->merges->merge($type, $edit->companyId, $edit->actorId, $survivor, $victim);
            $traceparent = '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01';
            $this->events->publish($type, $survivor['id'], $victim['id'], $version, $traceparent);
            if ($idempotency !== null && $this->idempotency !== null) {
                $this->idempotency->complete($edit->companyId, $scope, $idempotency['key'], 204, []);
            }
        });
    }
}
