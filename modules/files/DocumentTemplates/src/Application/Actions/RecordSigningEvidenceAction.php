<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Actions;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\RecordSigningEvidenceInput;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories\SigningEvidenceRepository;
use Illuminate\Database\Connection;

/**
 * Verifies source and artifact bytes outside DB transactions and atomically records
 * signing evidence + outbox event inside the worker transaction.
 */
final readonly class RecordSigningEvidenceAction
{
    public const string EVENT_TYPE = 'files.signing.evidence_recorded.v1';

    /**
     * @param ?Closure(array{nodeId: string, revisionKind?: string, revisionId: string}, string): ('ok'|'missing'|'mismatch'|'transient_unavailable') $byteVerifier
     * @param ?Closure(Connection, ScopeContext, string, array<string, mixed>): void $outboxWriter
     */
    public function __construct(
        private SigningEvidenceRepository $repository,
        private ?Closure $byteVerifier = null,
        private ?Closure $outboxWriter = null,
    ) {}

    /**
     * Performs byte verification outside any DB transaction (S04).
     *
     * @return array{ok: bool, reasonCode: ?string}
     */
    public function verifyBytesOutsideTransaction(Connection $db, RecordSigningEvidenceInput $input): array
    {
        if ($db->transactionLevel() !== 0) {
            throw new WireError('signing_evidence_unavailable', 503, 'Byte verification must run outside DB transactions.', true, 2);
        }

        if ($input->artifactRef === null || $input->artifactDigest === null) {
            return ['ok' => false, 'reasonCode' => 'artifact_unavailable'];
        }

        $verifier = $this->byteVerifier;
        if ($verifier === null) {
            return ['ok' => false, 'reasonCode' => 'artifact_unavailable'];
        }

        $sourceCheck = $verifier($input->sourceRef, $input->sourceDigest);
        if ($sourceCheck === 'transient_unavailable') {
            throw new WireError('signing_evidence_unavailable', 503, 'Source bytes temporarily unavailable.', true, 2);
        }
        if ($sourceCheck === 'missing') {
            return ['ok' => false, 'reasonCode' => 'source_unavailable'];
        }
        if ($sourceCheck === 'mismatch') {
            return ['ok' => false, 'reasonCode' => 'source_digest_mismatch'];
        }

        $artifactCheck = $verifier($input->artifactRef, $input->artifactDigest);
        if ($artifactCheck === 'transient_unavailable') {
            throw new WireError('signing_evidence_unavailable', 503, 'Artifact bytes temporarily unavailable.', true, 2);
        }
        if ($artifactCheck === 'missing') {
            return ['ok' => false, 'reasonCode' => 'artifact_unavailable'];
        }
        if ($artifactCheck === 'mismatch') {
            return ['ok' => false, 'reasonCode' => 'artifact_digest_mismatch'];
        }

        return ['ok' => true, 'reasonCode' => null];
    }

    /**
     * Atomically records verified signing evidence and outbox event inside the worker transaction.
     * For terminal invalid outcomes (missing/mismatched bytes), writes NO row to files.signing_evidence.
     *
     * @param array{ok: bool, reasonCode: ?string} $verification
     * @return array{state: 'verified'|'invalid', evidenceRef?: string, reasonCode?: string}
     */
    public function recordInTransaction(
        Connection $db,
        ScopeContext $scope,
        RecordSigningEvidenceInput $input,
        array $verification,
    ): array {
        $companyId = $scope->scopeId;
        if ($companyId === null) {
            throw new WireError('signing_evidence_denied', 403, 'Company scope is required.');
        }

        $inputDigest = $input->canonicalInputDigest();

        if (!$verification['ok']) {
            return [
                'state' => 'invalid',
                'reasonCode' => $verification['reasonCode'] ?? 'artifact_unavailable',
            ];
        }

        $existingByOp = $this->repository->findByOperationId($db, $companyId, $input->operationId);
        if ($existingByOp !== null) {
            if ($existingByOp['input_digest'] !== $inputDigest) {
                throw new WireError('signing_evidence_conflict', 409, 'Operation ID already used with different payload.');
            }

            return [
                'evidenceRef' => $existingByOp['id'],
                'state' => 'verified',
            ];
        }

        $existingByAttempt = $this->repository->findByAttemptAndReceipt($db, $companyId, $input->attemptRef, $input->receiptRef);
        if ($existingByAttempt !== null) {
            if ($existingByAttempt['input_digest'] !== $inputDigest) {
                throw new WireError('signing_evidence_conflict', 409, 'Attempt and receipt already recorded with different payload.');
            }

            return [
                'evidenceRef' => $existingByAttempt['id'],
                'state' => 'verified',
            ];
        }

        assert($input->artifactRef !== null && $input->artifactDigest !== null);

        $evidenceId = $this->repository->insert($db, [
            'company_id' => $companyId,
            'id' => UuidV7::generate(),
            'envelope_id' => $input->envelopeRef,
            'attempt_id' => $input->attemptRef,
            'party_id' => $input->partyRef,
            'profile_id' => $input->profileRef,
            'source_node_id' => $input->sourceRef['nodeId'],
            'source_revision_kind' => $input->sourceRef['revisionKind'],
            'source_revision_id' => $input->sourceRef['revisionId'],
            'source_digest' => $input->sourceDigest,
            'artifact_node_id' => $input->artifactRef['nodeId'],
            'artifact_revision_id' => $input->artifactRef['revisionId'],
            'artifact_digest' => $input->artifactDigest,
            'received_at' => $input->receivedAt ?? gmdate('Y-m-d\TH:i:s.v\Z'),
            'verdict' => 'valid',
            'verification_policy' => $input->verificationPolicy,
            'receipt_id' => $input->receiptRef,
            'operation_id' => $input->operationId,
            'input_digest' => $inputDigest,
        ]);

        // Outbox event payload intentionally excludes file bytes and personal fields (S11/S12).
        $eventPayload = [
            'envelopeRef' => $input->envelopeRef,
            'evidenceRef' => $evidenceId,
            'attemptRef' => $input->attemptRef,
            'receiptRef' => $input->receiptRef,
            'partyRef' => $input->partyRef,
            'profileRef' => $input->profileRef,
            'profileVersion' => $input->profileVersion,
            'operationId' => $input->operationId,
            'sourceRef' => $input->sourceRef,
            'sourceDigest' => $input->sourceDigest,
            'artifactRef' => $input->artifactRef,
            'artifactDigest' => $input->artifactDigest,
            'verdict' => 'valid',
        ];

        if ($this->outboxWriter !== null) {
            ($this->outboxWriter)($db, $scope, self::EVENT_TYPE, $eventPayload);
        }

        return [
            'evidenceRef' => $evidenceId,
            'state' => 'verified',
        ];
    }
}
