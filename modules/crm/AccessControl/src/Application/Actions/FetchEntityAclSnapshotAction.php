<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\AccessControl\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\AccessControl\Application\Ports\AccessAuthorityQueryPort;
use FlexCrm\Modules\AccessControl\Application\Ports\ResourceAclRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\Services\PolicySnapshotVerifier;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;

final readonly class FetchEntityAclSnapshotAction
{
    private const array ACL_ROLES = ['read' => 'reader', 'write' => 'writer', 'owner' => 'owner'];

    public function __construct(
        private ScopedDatabasePort $database,
        private AccessAuthorityQueryPort $authority,
        private ResourceAclRepositoryPort $resources,
        private PolicySnapshotVerifier $policies,
    ) {}

    public function execute(AccessEvaluationContext $context, string $type, string $id): array
    {
        if ($this->database->isActive()) {
            throw PolicySnapshotVerifier::unavailable();
        }
        $snapshot = $this->database->run(fn (): object =>
            $this->authority->fetchPolicySnapshot($this->authority->assertBoundConnection($context, 250), $context->accountId));
        $this->policies->verifyForRead($context, $snapshot);

        return $this->database->run(function () use ($context, $type, $id, $snapshot): array {
            $db = $this->authority->assertBoundConnection($context, 250);
            if ($snapshot != $this->authority->fetchPolicySnapshot($db, $context->accountId)) {
                throw PolicySnapshotVerifier::unavailable();
            }
            // Take the entity lock before any row lock can allocate this transaction's revision.
            if (!$this->authority->tryAcquireEntityAclLock($db, $context->companyId, $type, $id)) {
                throw PolicySnapshotVerifier::unavailable();
            }
            if ($this->authority->fetchActiveRoleState($db, $context) === null) {
                throw new HttpProblemException('active_role_mismatch', 403);
            }
            $epoch = $this->authority->currentTransactionEpoch($db);
            if ($epoch < 1 || $epoch > 9_007_199_254_740_991) {
                throw PolicySnapshotVerifier::unavailable();
            }
            $exists = $this->resources->resourceExistsInCompany($db, $type, $id, $context->companyId, $this->database->scope()->actorId);
            $entries = $exists === false
                ? []
                : $this->resources->fetchActiveEntityAclEntries($db, $context->companyId, $type, $id);
            if ($this->authority->fetchActiveRoleState($db, $context) === null
                || $snapshot != $this->authority->fetchPolicySnapshot($db, $context->accountId)
                || ($context->hasDeadline() && $context->remainingMs() === 0)) {
                throw PolicySnapshotVerifier::unavailable();
            }

            return [
                'entity_acl_epoch' => $epoch,
                'entries' => array_map(static fn (object $row): array => [
                    'subject_type' => $row->subject_type,
                    'subject_id' => $row->subject_id,
                    'role_key' => self::ACL_ROLES[$row->access_level] ?? throw PolicySnapshotVerifier::unavailable(),
                ], $entries),
            ];
        });
    }
}
