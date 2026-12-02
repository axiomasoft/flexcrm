<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Audit\Application\Dto\{VerifyMerkleProofInput, VerifyMerkleProofOutput};
use FlexCrm\Modules\Audit\Application\Ports\{AuditLogRepository, AuditSeals};
use FlexCrm\Modules\Audit\Application\Services\AuditMerkleVerifier;
use FlexCrm\Modules\Audit\Application\Support\AuditOperationScope;
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Infrastructure\Security\JcsAuditCanonicalizer;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;
use UnexpectedValueException;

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
#[ExposeMcp(name: 'audit_merkle_proof_verify', description: 'Verify Merkle inclusion and Ed25519 signature for an audit log event.', readOnlyHint: true)]
#[RequiresPermission('audit.log.view')]
#[RequiresEntitlement(featureKey: 'audit.core.enabled', appSlot: 'plan:base')]
final readonly class VerifyMerkleProofQuery
{
    public function __construct(
        private ?AuditLogRepository $log = null,
        private ?AuditSeals $seals = null,
        private ?AuditSigner $signer = null,
        private ?AuditMerkleVerifier $verifier = null,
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

        $scope = AuditOperationScope::fromContext($ctx);
        $row = $this->log->event($scope, $input->eventId);
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'audit.event_not_found', 'Audit event was not found.');
        }

        $proof = $this->seals->proof($scope, $input->eventId, (string) $row['created_at']);
        if ($proof === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'audit.proof_not_found', 'Audit Merkle proof was not found for event.');
        }

        $verifier = $this->verifier ?? new AuditMerkleVerifier(new AuditCanonicalRow(new JcsAuditCanonicalizer()), $this->signer);
        try {
            $verifier->verify($row, $proof);
            $verified = true;
        } catch (UnexpectedValueException) {
            $verified = false;
        }

        return new VerifyMerkleProofOutput(
            $input->eventId,
            $verified,
            (string) ($proof['partition_name'] ?? ''),
            (string) ($proof['merkle_root'] ?? ''),
            array_values(array_map(static fn (mixed $item): string => (string) $item, $proof['inclusion_path'] ?? [])),
        );
    }
}
