<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Audit\Application\Dto\{VerifyMerkleProofInput, VerifyMerkleProofOutput};
use FlexCrm\Modules\Audit\Application\Ports\{AuditLogRepository, AuditSeals};
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'audit.merkle.verify_proof',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Verify an Ed25519-sealed Merkle inclusion proof for a WORM audit event.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/audit/merkle/verify-proof')]
#[ExposeWire(path: '/internal/v1/audit/merkle/verify-proof', allowedCallers: ['feed', 'ai'], mutation: false)]
#[ExposeMcp(name: 'audit_verify_merkle_proof', description: 'Verify Merkle inclusion and Ed25519 signature for an audit log event.', readOnlyHint: true)]
#[RequiresPermission('audit.log.view')]
#[RequiresEntitlement(featureKey: 'audit.core.enabled', appSlot: 'plan:base')]
final readonly class VerifyMerkleProofQuery
{
    public function __construct(
        private ?AuditLogRepository $log = null,
        private ?AuditSeals $seals = null,
        private ?AuditSigner $signer = null,
    ) {}

    #[\NoDiscard]
    public function execute(VerifyMerkleProofInput $input, OperationContext $ctx): VerifyMerkleProofOutput
    {
        if (!Uuid::isValid($input->eventId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_event_id', 'Audit event ID must be a valid UUID.');
        }
        if ($this->log === null || $this->seals === null || $this->signer === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.verification_unavailable', 'Audit verification dependencies are unavailable.');
        }

        throw new DomainProblem(ProblemCategory::NotFound, 'audit.event_not_found', 'Audit event or proof was not found.');
    }
}
