<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Repositories;

use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use Illuminate\Database\ConnectionInterface;

/**
 * Persistence boundary for F9.4 simulator attempt cancellation, reconciliation,
 * and signed simulator receipt ingestion.
 *
 * Enforces:
 * - Tenant isolation via company_id + PG 19 InitPlan RLS
 * - Optimistic concurrency (`expectedVersion` -> 409 `version_conflict`)
 * - Immutable profile binding (`profile_version` & `sourceDigest` checked before transition)
 * - Idempotent receipt dedup (`receiptRef` + canonical payload hash -> 202 replay or 409 conflict)
 * - Terminal conflict routing to `conflict` state for manual review
 * - Zero party/envelope confirmation before verified Files evidence (S04/S05)
 */
final readonly class ReconcileSigningAttemptRepository
{
    private const array CANCELLABLE_STATES = ['intent', 'sent', 'uncertain', 'verifying'];
    private const array TERMINAL_STATES = ['confirmed', 'refused', 'expired', 'cancelled'];

    /**
     * Requests cancellation of an in-flight simulator signing attempt.
     *
     * @return array{attemptRef: string, operationId: string, state: 'cancel_requested', statusUrl: string}
     */
    public function requestCancel(
        ConnectionInterface $db,
        string $companyId,
        string $attemptId,
        int $expectedVersion,
        string $reason,
        string $idempotencyKey,
    ): array {
        $operationId = $this->deterministicOperationId('workflows.signing.attempts.cancel', $companyId, $attemptId, $idempotencyKey);
        $cancelMarker = 'cancel:' . $operationId . ':' . substr(hash('sha256', $reason), 0, 16);

        $attempt = $db->selectOne(
            <<<'SQL'
            SELECT id, state, version, evidence_id, provider_operation_ref
            FROM workflows.signing_attempts
            WHERE company_id = ? AND id = ?
            FOR UPDATE
            SQL,
            [$companyId, $attemptId],
        );

        if ($attempt === null) {
            throw WorkflowsProblems::fromCode('signing_attempt_not_found', 404, 'Signing attempt not found.');
        }

        // Idempotent replay check for the same cancel operationId
        $existingRef = $attempt->provider_operation_ref !== null ? (string) $attempt->provider_operation_ref : null;
        if ($existingRef !== null && str_starts_with($existingRef, 'cancel:' . $operationId . ':')) {
            if ($existingRef !== $cancelMarker) {
                throw WorkflowsProblems::fromCode('idempotency_conflict', 409, 'Idempotency-Key already used with a different cancel reason.');
            }

            return [
                'attemptRef' => (string) $attempt->id,
                'operationId' => $operationId,
                'state' => 'cancel_requested',
                'statusUrl' => '/api/v1/processes/signing/attempts/' . (string) $attempt->id,
            ];
        }

        $state = (string) $attempt->state;
        if ($state === 'confirmed' || $attempt->evidence_id !== null) {
            throw WorkflowsProblems::fromCode('attempt_already_confirmed', 409, 'Signing attempt already has verified evidence and cannot be cancelled.');
        }

        if (!in_array($state, self::CANCELLABLE_STATES, true)) {
            throw WorkflowsProblems::fromCode('attempt_not_cancellable', 409, 'Signing attempt is not in a cancellable state.');
        }

        if ((int) $attempt->version !== $expectedVersion) {
            throw WorkflowsProblems::fromCode('version_conflict', 409, 'Signing attempt version conflict.');
        }

        $db->update(
            <<<'SQL'
            UPDATE workflows.signing_attempts
            SET state = 'uncertain',
                provider_operation_ref = COALESCE(provider_operation_ref, ?),
                version = version + 1,
                updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND id = ?
            SQL,
            [$cancelMarker, $companyId, $attemptId],
        );

        return [
            'attemptRef' => (string) $attempt->id,
            'operationId' => $operationId,
            'state' => 'cancel_requested',
            'statusUrl' => '/api/v1/processes/signing/attempts/' . (string) $attempt->id,
        ];
    }

    /**
     * Requests reconciliation of an existing signing attempt without creating a new provider effect.
     *
     * @return array{attemptRef: string, operationId: string, state: 'reconciling', statusUrl: string}
     */
    public function requestReconcile(
        ConnectionInterface $db,
        string $companyId,
        string $attemptId,
        int $expectedVersion,
        ?string $reason,
        string $idempotencyKey,
        ?int $expectedProfileVersion = null,
    ): array {
        $operationId = $this->deterministicOperationId('workflows.signing.attempts.reconcile', $companyId, $attemptId, $idempotencyKey);
        $reconcileMarker = 'reconcile:' . $operationId . ':' . substr(hash('sha256', (string) ($reason ?? '') . '|' . $expectedVersion), 0, 16);

        $attempt = $db->selectOne(
            <<<'SQL'
            SELECT a.id, a.state, a.version, a.profile_id, a.operation_id, a.provider_operation_ref,
                   p.profile_version, p.retired_at
            FROM workflows.signing_attempts a
            INNER JOIN workflows.signing_profiles p
                ON p.company_id = a.company_id AND p.id = a.profile_id
            WHERE a.company_id = ? AND a.id = ?
            FOR UPDATE OF a
            SQL,
            [$companyId, $attemptId],
        );

        if ($attempt === null) {
            throw WorkflowsProblems::fromCode('signing_attempt_not_found', 404, 'Signing attempt not found.');
        }

        $existingRef = $attempt->provider_operation_ref !== null ? (string) $attempt->provider_operation_ref : null;
        if ($existingRef !== null && str_starts_with($existingRef, 'reconcile:' . $operationId . ':')) {
            if ($existingRef !== $reconcileMarker) {
                throw WorkflowsProblems::fromCode('idempotency_conflict', 409, 'Idempotency-Key already used with different reconcile parameters.');
            }

            return [
                'attemptRef' => (string) $attempt->id,
                'operationId' => $operationId,
                'state' => 'reconciling',
                'statusUrl' => '/api/v1/processes/signing/attempts/' . (string) $attempt->id,
            ];
        }

        if ($expectedProfileVersion !== null && (int) $attempt->profile_version !== $expectedProfileVersion) {
            throw WorkflowsProblems::fromCode('locked_profile_revision_changed', 409, 'Locked signing profile version does not match.');
        }

        if ((int) $attempt->version !== $expectedVersion) {
            throw WorkflowsProblems::fromCode('version_conflict', 409, 'Signing attempt version conflict.');
        }

        $state = (string) $attempt->state;
        $nextState = in_array($state, ['intent', 'sent', 'uncertain'], true) ? 'verifying' : $state;

        $db->update(
            <<<'SQL'
            UPDATE workflows.signing_attempts
            SET state = ?,
                provider_operation_ref = COALESCE(provider_operation_ref, ?),
                version = version + 1,
                updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND id = ?
            SQL,
            [$nextState, $reconcileMarker, $companyId, $attemptId],
        );

        return [
            'attemptRef' => (string) $attempt->id,
            'operationId' => $operationId,
            'state' => 'reconciling',
            'statusUrl' => '/api/v1/processes/signing/attempts/' . (string) $attempt->id,
        ];
    }

    /**
     * Records a signed simulator receipt callback (`workflows.signing.simulator.receipts`).
     *
     * Rules:
     * - Dedup by `receiptRef`: identical canonical input -> replay (202); different input -> 409.
     * - Verifies attempt, locked profileVersion, sourceDigest, and both deadlines.
     * - Terminal conflict (e.g. late `succeeded` after `cancelled`/`expired`) -> `conflict` state for review.
     * - Positive `succeeded` receipt NEVER marks party/envelope confirmed directly; it sets `verifying`
     *   so Files evidence (`files.signing.evidence.record`) gates the party transition.
     *
     * @param array{
     *     receiptRef: string,
     *     attemptRef: string,
     *     status: 'succeeded'|'refused'|'expired'|'cancelled',
     *     profileVersion: int,
     *     occurredAt: string,
     *     sourceDigest: string,
     *     artifactRef?: array{nodeId: string, revisionId: string},
     *     artifactDigest?: string
     * } $receipt
     * @return array{
     *     receiptRef: string,
     *     attemptRef: string,
     *     envelopeRef: string,
     *     partyId: string,
     *     operationId: string,
     *     attemptState: string,
     *     replayed: bool,
     *     requiresFilesEvidence: bool,
     *     conflict: bool
     * }
     */
    public function recordSimulatedReceipt(
        ConnectionInterface $db,
        string $companyId,
        array $receipt,
    ): array {
        $canonicalHash = substr(hash('sha256', json_encode($receipt, JSON_THROW_ON_ERROR)), 0, 32);
        $receiptMarker = 'sim:' . $receipt['receiptRef'] . ':' . $canonicalHash;

        $row = $db->selectOne(
            <<<'SQL'
            SELECT a.id, a.party_id, a.profile_id, a.state, a.operation_id, a.evidence_id,
                   a.provider_operation_ref, a.process_due_at, a.provider_expires_at,
                   p.envelope_id,
                   e.revision_id, encode(e.digest, 'hex') AS digest_hex,
                   pr.profile_version
            FROM workflows.signing_attempts a
            INNER JOIN workflows.signing_parties p
                ON p.company_id = a.company_id AND p.id = a.party_id
            INNER JOIN workflows.signing_envelopes e
                ON e.company_id = p.company_id AND e.id = p.envelope_id
            INNER JOIN workflows.signing_profiles pr
                ON pr.company_id = a.company_id AND pr.id = a.profile_id
            WHERE a.company_id = ? AND a.id = ?
            FOR UPDATE OF a
            SQL,
            [$companyId, $receipt['attemptRef']],
        );

        if ($row === null) {
            throw WorkflowsProblems::fromCode('signing_attempt_not_found', 404, 'Signing attempt not found.');
        }

        // Dedup by receiptRef
        $existingRef = $row->provider_operation_ref !== null ? (string) $row->provider_operation_ref : null;
        if ($existingRef !== null && str_starts_with($existingRef, 'sim:' . $receipt['receiptRef'] . ':')) {
            if ($existingRef !== $receiptMarker) {
                throw WorkflowsProblems::fromCode('idempotency_conflict', 409, 'Simulator receiptRef already recorded with different canonical input.');
            }

            return [
                'receiptRef' => $receipt['receiptRef'],
                'attemptRef' => (string) $row->id,
                'envelopeRef' => (string) $row->envelope_id,
                'partyId' => (string) $row->party_id,
                'operationId' => (string) $row->operation_id,
                'attemptState' => (string) $row->state,
                'replayed' => true,
                'requiresFilesEvidence' => $receipt['status'] === 'succeeded' && (string) $row->state === 'verifying',
                'conflict' => (string) $row->state === 'conflict',
            ];
        }

        // Verify locked profileVersion and sourceDigest
        if ((int) $row->profile_version !== $receipt['profileVersion']) {
            throw WorkflowsProblems::fromCode('signing_profile_version_mismatch', 409, 'Simulator receipt profileVersion does not match the locked attempt profile.');
        }

        if (!hash_equals(strtolower((string) $row->digest_hex), strtolower($receipt['sourceDigest']))) {
            throw WorkflowsProblems::fromCode('signing_digest_mismatch', 409, 'Simulator receipt sourceDigest does not match the sealed envelope digest.');
        }

        $currentState = (string) $row->state;
        $incomingStatus = $receipt['status'];
        $occurredTs = strtotime($receipt['occurredAt']);
        $processDueTs = strtotime((string) $row->process_due_at);
        $providerExpTs = strtotime((string) $row->provider_expires_at);

        // Terminal conflict detection -> route to `conflict` for manual review
        if (in_array($currentState, self::TERMINAL_STATES, true)) {
            $mappedIncoming = $incomingStatus === 'succeeded' ? 'confirmed' : $incomingStatus;
            if ($currentState !== $mappedIncoming) {
                $db->update(
                    <<<'SQL'
                    UPDATE workflows.signing_attempts
                    SET state = 'conflict',
                        provider_operation_ref = ?,
                        version = version + 1,
                        updated_at = pg_catalog.clock_timestamp()
                    WHERE company_id = ? AND id = ?
                    SQL,
                    [$receiptMarker, $companyId, $receipt['attemptRef']],
                );

                return [
                    'receiptRef' => $receipt['receiptRef'],
                    'attemptRef' => (string) $row->id,
                    'envelopeRef' => (string) $row->envelope_id,
                    'partyId' => (string) $row->party_id,
                    'operationId' => (string) $row->operation_id,
                    'attemptState' => 'conflict',
                    'replayed' => false,
                    'requiresFilesEvidence' => false,
                    'conflict' => true,
                ];
            }

            // Same terminal state already recorded
            return [
                'receiptRef' => $receipt['receiptRef'],
                'attemptRef' => (string) $row->id,
                'envelopeRef' => (string) $row->envelope_id,
                'partyId' => (string) $row->party_id,
                'operationId' => (string) $row->operation_id,
                'attemptState' => $currentState,
                'replayed' => true,
                'requiresFilesEvidence' => false,
                'conflict' => false,
            ];
        }

        // Late confirmation after provider window or process deadline -> uncertain (reconcile required)
        if ($incomingStatus === 'succeeded'
            && $occurredTs !== false
            && (($providerExpTs !== false && $occurredTs > $providerExpTs)
                || ($processDueTs !== false && $occurredTs > $processDueTs))) {
            $db->update(
                <<<'SQL'
                UPDATE workflows.signing_attempts
                SET state = 'uncertain',
                    provider_operation_ref = ?,
                    version = version + 1,
                    updated_at = pg_catalog.clock_timestamp()
                WHERE company_id = ? AND id = ?
                SQL,
                [$receiptMarker, $companyId, $receipt['attemptRef']],
            );

            return [
                'receiptRef' => $receipt['receiptRef'],
                'attemptRef' => (string) $row->id,
                'envelopeRef' => (string) $row->envelope_id,
                'partyId' => (string) $row->party_id,
                'operationId' => (string) $row->operation_id,
                'attemptState' => 'uncertain',
                'replayed' => false,
                'requiresFilesEvidence' => false,
                'conflict' => false,
            ];
        }

        // Positive `succeeded` receipt sets `verifying` (never `confirmed` directly; Files F9.5 gates transition)
        $nextAttemptState = $incomingStatus === 'succeeded' ? 'verifying' : $incomingStatus;

        $db->update(
            <<<'SQL'
            UPDATE workflows.signing_attempts
            SET state = ?,
                provider_operation_ref = ?,
                sent_at = COALESCE(sent_at, pg_catalog.clock_timestamp()),
                version = version + 1,
                updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND id = ?
            SQL,
            [$nextAttemptState, $receiptMarker, $companyId, $receipt['attemptRef']],
        );

        return [
            'receiptRef' => $receipt['receiptRef'],
            'attemptRef' => (string) $row->id,
            'envelopeRef' => (string) $row->envelope_id,
            'partyId' => (string) $row->party_id,
            'operationId' => (string) $row->operation_id,
            'attemptState' => $nextAttemptState,
            'replayed' => false,
            'requiresFilesEvidence' => $incomingStatus === 'succeeded',
            'conflict' => false,
        ];
    }

    private function deterministicOperationId(string $op, string $companyId, string $attemptId, string $idempotencyKey): string
    {
        $hash = hash('sha256', "{$op}\0{$companyId}\0{$attemptId}\0{$idempotencyKey}");
        return sprintf(
            '%s-%s-5%s-%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            dechex((hexdec(substr($hash, 16, 2)) & 0x3f) | 0x80) . substr($hash, 18, 2),
            substr($hash, 20, 12),
        );
    }
}
