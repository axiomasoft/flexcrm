<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Repositories;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Workflows\Application\Dtos\AdvanceSigningPartyInput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use Illuminate\Database\ConnectionInterface;

/**
 * Persistence boundary for `workflows.signing_attempts`, party queue progression,
 * and envelope completion checks.
 *
 * All transitions enforce:
 * - legalEntityRef binding between envelope and profile
 * - sequential party ordinal ordering (party N+1 cannot start before all required ordinal N parties are confirmed)
 * - exact source revision & digest match before applying evidence
 * - idempotent replay (duplicate confirmed/refused/expired delivery is a no-op with single state transition)
 * - no manual drag-to-signed without verified Files evidence
 */
final readonly class AdvanceSigningPartyRepository
{
    /**
     * Reads an envelope with its ordered parties and latest attempt state per party.
     *
     * @return array{
     *     envelopeRef: string,
     *     state: string,
     *     version: int,
     *     legalEntityRef: string,
     *     subjectRef: array{kind: string, id: string},
     *     sourceRef: array{nodeId: string, revisionKind: string, revisionId: string},
     *     parties: list<array{partyId: string, ordinal: int, identityRef: string, authorityRef: string, required: bool, state: string, latestAttemptId: ?string, latestAttemptState: ?string}>,
     *     allowedActions: list<string>
     * }|null
     */
    public function readEnvelope(ConnectionInterface $db, string $companyId, string $envelopeId, string $actorId, bool $canSend): ?array
    {
        $envelope = $db->selectOne(
            <<<'SQL'
            SELECT id, state, version, legal_entity_ref, subject_type, subject_id, node_id, revision_kind, revision_id
            FROM workflows.signing_envelopes
            WHERE company_id = ? AND id = ?
            SQL,
            [$companyId, $envelopeId],
        );

        if ($envelope === null) {
            return null;
        }

        $partyRows = $db->select(
            <<<'SQL'
            SELECT p.id, p.ordinal, p.identity_ref, p.authority_ref, p.required, p.state,
                   a.id AS latest_attempt_id, a.state AS latest_attempt_state
            FROM workflows.signing_parties p
            LEFT JOIN LATERAL (
                SELECT id, state
                FROM workflows.signing_attempts
                WHERE company_id = p.company_id AND party_id = p.id
                ORDER BY created_at DESC, id DESC
                LIMIT 1
            ) a ON true
            WHERE p.company_id = ? AND p.envelope_id = ?
            ORDER BY p.ordinal ASC, p.id ASC
            SQL,
            [$companyId, $envelopeId],
        );

        $parties = [];
        $hasReadyParty = false;
        foreach ($partyRows as $row) {
            $pState = (string) $row->state;
            if (in_array($pState, ['waiting', 'ready'], true)) {
                $hasReadyParty = true;
            }
            $parties[] = [
                'partyId' => (string) $row->id,
                'ordinal' => (int) $row->ordinal,
                'identityRef' => (string) $row->identity_ref,
                'authorityRef' => (string) $row->authority_ref,
                'required' => (bool) $row->required,
                'state' => $pState,
                'latestAttemptId' => $row->latest_attempt_id !== null ? (string) $row->latest_attempt_id : null,
                'latestAttemptState' => $row->latest_attempt_state !== null ? (string) $row->latest_attempt_state : null,
            ];
        }

        $envState = (string) $envelope->state;
        $allowedActions = [];
        if ($canSend && $hasReadyParty && in_array($envState, ['draft', 'ready', 'pending'], true)) {
            $allowedActions[] = 'send';
        }
        if (in_array($envState, ['refused', 'expired'], true)) {
            $allowedActions[] = 'recreate_version';
        }

        return [
            'envelopeRef' => (string) $envelope->id,
            'state' => $envState,
            'version' => (int) $envelope->version,
            'legalEntityRef' => (string) $envelope->legal_entity_ref,
            'subjectRef' => [
                'kind' => (string) $envelope->subject_type,
                'id' => (string) $envelope->subject_id,
            ],
            'sourceRef' => [
                'nodeId' => (string) $envelope->node_id,
                'revisionKind' => (string) $envelope->revision_kind,
                'revisionId' => (string) $envelope->revision_id,
            ],
            'parties' => $parties,
            'allowedActions' => $allowedActions,
        ];
    }

    /**
     * Reads a signing attempt scoped to company_id and visible only to the party actor or authorized reader.
     *
     * @return array{
     *     attemptRef: string,
     *     partyId: string,
     *     envelopeRef: string,
     *     state: string,
     *     operationId: string,
     *     evidenceId: ?string,
     *     processDueAt: string,
     *     providerExpiresAt: string,
     *     version: int,
     *     nextCheckAt: ?string
     * }|null
     */
    public function readAttempt(ConnectionInterface $db, string $companyId, string $attemptId, string $actorId, bool $canViewAll): ?array
    {
        $row = $db->selectOne(
            <<<'SQL'
            SELECT a.id, a.party_id, p.envelope_id, p.identity_ref, a.state, a.operation_id,
                   a.evidence_id, a.process_due_at, a.provider_expires_at, a.version
            FROM workflows.signing_attempts a
            INNER JOIN workflows.signing_parties p
                ON p.company_id = a.company_id AND p.id = a.party_id
            WHERE a.company_id = ? AND a.id = ?
            SQL,
            [$companyId, $attemptId],
        );

        if ($row === null) {
            return null;
        }

        if (!$canViewAll && strtolower((string) $row->identity_ref) !== strtolower($actorId)) {
            return null;
        }

        $state = (string) $row->state;
        $nextCheckAt = in_array($state, ['intent', 'sent', 'uncertain', 'verifying'], true)
            ? gmdate('c', time() + 30)
            : null;

        return [
            'attemptRef' => (string) $row->id,
            'partyId' => (string) $row->party_id,
            'envelopeRef' => (string) $row->envelope_id,
            'state' => $state,
            'operationId' => (string) $row->operation_id,
            'evidenceId' => $row->evidence_id !== null ? (string) $row->evidence_id : null,
            'processDueAt' => (string) $row->process_due_at,
            'providerExpiresAt' => (string) $row->provider_expires_at,
            'version' => (int) $row->version,
            'nextCheckAt' => $nextCheckAt,
        ];
    }

    /**
     * Persists a durable signing attempt intent BEFORE any simulator/Files I/O (S04/S05).
     *
     * @return array{attemptRef: string, operationId: string, state: 'queued', environment: 'simulator', statusUrl: string}
     */
    public function createAttemptIntent(
        ConnectionInterface $db,
        string $companyId,
        string $envelopeId,
        string $partyId,
        int $expectedVersion,
        string $profileRef,
        int $profileVersion,
        string $idempotencyKey,
        string $processDueAt,
        string $providerExpiresAt,
    ): array {
        $operationId = $this->deterministicOperationId($companyId, $envelopeId, $idempotencyKey);

        // Idempotent replay check by deterministic operation_id
        $existing = $db->selectOne(
            <<<'SQL'
            SELECT a.id, a.party_id, a.profile_id, a.operation_id
            FROM workflows.signing_attempts a
            WHERE a.company_id = ? AND a.operation_id = ?
            SQL,
            [$companyId, $operationId],
        );

        if ($existing !== null) {
            if (strtolower((string) $existing->party_id) !== strtolower($partyId)
                || strtolower((string) $existing->profile_id) !== strtolower($profileRef)) {
                throw WorkflowsProblems::fromCode('idempotency_conflict', 409, 'Idempotency-Key already used with different signing attempt parameters.');
            }

            $attemptRef = (string) $existing->id;
            return [
                'attemptRef' => $attemptRef,
                'operationId' => (string) $existing->operation_id,
                'state' => 'queued',
                'environment' => 'simulator',
                'statusUrl' => '/api/v1/processes/signing/attempts/' . $attemptRef,
            ];
        }

        $envelope = $db->selectOne(
            <<<'SQL'
            SELECT id, state, version, legal_entity_ref
            FROM workflows.signing_envelopes
            WHERE company_id = ? AND id = ?
            SQL,
            [$companyId, $envelopeId],
        );

        if ($envelope === null) {
            throw WorkflowsProblems::fromCode('signing_envelope_not_found', 404, 'Signing envelope not found.');
        }

        if ((int) $envelope->version !== $expectedVersion) {
            throw WorkflowsProblems::fromCode('version_conflict', 409, 'Signing envelope version conflict.');
        }

        if (!in_array((string) $envelope->state, ['draft', 'ready', 'pending'], true)) {
            throw WorkflowsProblems::fromCode('signing_envelope_closed', 409, 'Signing envelope is no longer open for attempts.');
        }

        // Verify profile exists, matches version, and belongs to the exact same legal_entity_ref
        $profile = $db->selectOne(
            <<<'SQL'
            SELECT id, legal_entity_ref, provider, provider_scope_key, profile_version, retired_at
            FROM workflows.signing_profiles
            WHERE company_id = ? AND id = ?
            SQL,
            [$companyId, $profileRef],
        );

        if ($profile === null) {
            throw WorkflowsProblems::fromCode('signing_profile_not_found', 404, 'Signing profile not found.');
        }

        if (strtolower((string) $profile->legal_entity_ref) !== strtolower((string) $envelope->legal_entity_ref)) {
            throw WorkflowsProblems::fromCode('signing_profile_legal_entity_mismatch', 409, 'Signing profile belongs to a different legal entity.');
        }

        if ((int) $profile->profile_version !== $profileVersion) {
            throw WorkflowsProblems::fromCode('signing_profile_version_mismatch', 409, 'Signing profile version mismatch.');
        }

        if ($profile->retired_at !== null) {
            throw WorkflowsProblems::fromCode('signing_profile_retired', 409, 'Signing profile is retired.');
        }

        // Verify party belongs to envelope and sequential ordinal order is respected
        $parties = $db->select(
            <<<'SQL'
            SELECT id, ordinal, required, state
            FROM workflows.signing_parties
            WHERE company_id = ? AND envelope_id = ?
            ORDER BY ordinal ASC, id ASC
            SQL,
            [$companyId, $envelopeId],
        );

        $targetParty = null;
        foreach ($parties as $p) {
            if (strtolower((string) $p->id) === strtolower($partyId)) {
                $targetParty = $p;
                break;
            }
        }

        if ($targetParty === null) {
            throw WorkflowsProblems::fromCode('signing_party_not_found', 404, 'Signing party not found on this envelope.');
        }

        if (!in_array((string) $targetParty->state, ['waiting', 'ready'], true)) {
            throw WorkflowsProblems::fromCode('signing_party_not_pending', 409, 'Signing party is already finalized.');
        }

        $targetOrdinal = (int) $targetParty->ordinal;
        foreach ($parties as $p) {
            if ((int) $p->ordinal < $targetOrdinal && (bool) $p->required && (string) $p->state !== 'confirmed') {
                throw WorkflowsProblems::fromCode('signing_party_out_of_order', 409, 'Previous required signing party must be confirmed first.');
            }
        }

        // Check for an already-open attempt on this party
        $openAttempt = $db->selectOne(
            <<<'SQL'
            SELECT id
            FROM workflows.signing_attempts
            WHERE company_id = ? AND party_id = ?
              AND state IN ('intent','sent','uncertain','verifying','conflict')
            SQL,
            [$companyId, $partyId],
        );

        if ($openAttempt !== null) {
            throw WorkflowsProblems::fromCode('signing_attempt_already_open', 409, 'An active signing attempt already exists for this party.');
        }

        $attemptId = UuidV7::generate();
        $db->insert(
            <<<'SQL'
            INSERT INTO workflows.signing_attempts (
                company_id, id, party_id, profile_id, provider_scope_key,
                process_due_at, provider_expires_at, operation_id
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            SQL,
            [
                $companyId,
                $attemptId,
                $partyId,
                $profileRef,
                (string) $profile->provider_scope_key,
                $processDueAt,
                $providerExpiresAt,
                $operationId,
            ],
        );

        return [
            'attemptRef' => $attemptId,
            'operationId' => $operationId,
            'state' => 'queued',
            'environment' => 'simulator',
            'statusUrl' => '/api/v1/processes/signing/attempts/' . $attemptId,
        ];
    }

    /**
     * Marks an attempt as verifying/sent/uncertain after worker dispatch (worker role).
     */
    public function markAttemptDispatched(
        ConnectionInterface $db,
        string $companyId,
        string $attemptId,
        string $providerOperationRef,
        string $nextState = 'verifying',
    ): void {
        if (!in_array($nextState, ['sent', 'uncertain', 'verifying'], true)) {
            throw WorkflowsProblems::fromCode('invalid_attempt_state', 422, 'Unsupported dispatch state.');
        }

        $db->update(
            <<<'SQL'
            UPDATE workflows.signing_attempts
            SET state = ?,
                provider_operation_ref = COALESCE(provider_operation_ref, ?),
                sent_at = COALESCE(sent_at, pg_catalog.clock_timestamp()),
                version = version + 1,
                updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND id = ? AND state IN ('intent', 'sent', 'uncertain')
            SQL,
            [$nextState, $providerOperationRef, $companyId, $attemptId],
        );
    }

    /**
     * Applies a verified outcome to the signing attempt, advances the party, and updates the envelope
     * in a single local transaction (worker role).
     *
     * Idempotent: replaying the same outcome for an already-terminal attempt returns `applied: false`
     * with zero duplicate transitions.
     *
     * @return array{
     *     applied: bool,
     *     attemptRef: string,
     *     attemptState: string,
     *     partyId: string,
     *     partyState: string,
     *     envelopeRef: string,
     *     envelopeState: string,
     *     nextPartyId: ?string
     * }
     */
    public function applyVerifiedOutcome(
        ConnectionInterface $db,
        string $companyId,
        AdvanceSigningPartyInput $input,
    ): array {
        $envelope = $db->selectOne(
            <<<'SQL'
            SELECT id, state, revision_id, encode(digest, 'hex') AS digest_hex
            FROM workflows.signing_envelopes
            WHERE company_id = ? AND id = ?
            FOR UPDATE
            SQL,
            [$companyId, $input->envelopeId],
        );

        if ($envelope === null) {
            throw WorkflowsProblems::fromCode('signing_envelope_not_found', 404, 'Signing envelope not found.');
        }

        // Reject stale revision or mismatched digest (S11 / F9.2 §5)
        if (strtolower((string) $envelope->revision_id) !== $input->sourceRevisionId
            || !hash_equals(strtolower((string) $envelope->digest_hex), $input->sourceDigest)) {
            throw WorkflowsProblems::fromCode('signing_revision_mismatch', 409, 'Evidence source revision or digest does not match the envelope.');
        }

        $attempt = $db->selectOne(
            <<<'SQL'
            SELECT id, party_id, state, operation_id, evidence_id
            FROM workflows.signing_attempts
            WHERE company_id = ? AND id = ?
            FOR UPDATE
            SQL,
            [$companyId, $input->attemptId],
        );

        if ($attempt === null) {
            throw WorkflowsProblems::fromCode('signing_attempt_not_found', 404, 'Signing attempt not found.');
        }

        // Verify exact party and operationId binding
        if (strtolower((string) $attempt->party_id) !== $input->partyId
            || strtolower((string) $attempt->operation_id) !== $input->operationId) {
            throw WorkflowsProblems::fromCode('signing_attempt_binding_mismatch', 409, 'Attempt does not match party or operationId.');
        }

        $party = $db->selectOne(
            <<<'SQL'
            SELECT id, envelope_id, ordinal, required, state
            FROM workflows.signing_parties
            WHERE company_id = ? AND id = ? AND envelope_id = ?
            FOR UPDATE
            SQL,
            [$companyId, $input->partyId, $input->envelopeId],
        );

        if ($party === null) {
            throw WorkflowsProblems::fromCode('signing_party_not_found', 404, 'Signing party not found on envelope.');
        }

        $currentAttemptState = (string) $attempt->state;
        if (in_array($currentAttemptState, ['confirmed', 'refused', 'expired', 'cancelled'], true)) {
            // Replay of already-terminal attempt: idempotent no-op
            return [
                'applied' => false,
                'attemptRef' => (string) $attempt->id,
                'attemptState' => $currentAttemptState,
                'partyId' => (string) $party->id,
                'partyState' => (string) $party->state,
                'envelopeRef' => (string) $envelope->id,
                'envelopeState' => (string) $envelope->state,
                'nextPartyId' => null,
            ];
        }

        // Transition attempt
        $db->update(
            <<<'SQL'
            UPDATE workflows.signing_attempts
            SET state = ?,
                evidence_id = COALESCE(?, evidence_id),
                version = version + 1,
                updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND id = ?
            SQL,
            [$input->outcome, $input->evidenceId, $companyId, $input->attemptId],
        );

        // Transition party
        $db->update(
            <<<'SQL'
            UPDATE workflows.signing_parties
            SET state = ?,
                version = version + 1,
                updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND id = ?
            SQL,
            [$input->outcome, $companyId, $input->partyId],
        );

        // Evaluate envelope state and next party in queue
        $allParties = $db->select(
            <<<'SQL'
            SELECT id, ordinal, required, state
            FROM workflows.signing_parties
            WHERE company_id = ? AND envelope_id = ?
            ORDER BY ordinal ASC, id ASC
            SQL,
            [$companyId, $input->envelopeId],
        );

        $nextEnvelopeState = 'pending';
        $nextPartyId = null;

        if ($input->outcome === 'refused') {
            $nextEnvelopeState = 'refused';
        } elseif ($input->outcome === 'expired') {
            $nextEnvelopeState = 'expired';
        } else {
            $allRequiredConfirmed = true;
            foreach ($allParties as $p) {
                if ((bool) $p->required && (string) $p->state !== 'confirmed') {
                    $allRequiredConfirmed = false;
                    if ($nextPartyId === null && in_array((string) $p->state, ['waiting', 'ready'], true)) {
                        $nextPartyId = (string) $p->id;
                    }
                }
            }

            if ($allRequiredConfirmed) {
                $nextEnvelopeState = 'complete';
            } elseif ($nextPartyId !== null) {
                // Promote next party from waiting -> ready
                $db->update(
                    <<<'SQL'
                    UPDATE workflows.signing_parties
                    SET state = 'ready',
                        version = version + 1,
                        updated_at = pg_catalog.clock_timestamp()
                    WHERE company_id = ? AND id = ? AND state = 'waiting'
                    SQL,
                    [$companyId, $nextPartyId],
                );
            }
        }

        $db->update(
            <<<'SQL'
            UPDATE workflows.signing_envelopes
            SET state = ?,
                version = version + 1,
                updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND id = ?
            SQL,
            [$nextEnvelopeState, $companyId, $input->envelopeId],
        );

        return [
            'applied' => true,
            'attemptRef' => $input->attemptId,
            'attemptState' => $input->outcome,
            'partyId' => $input->partyId,
            'partyState' => $input->outcome,
            'envelopeRef' => $input->envelopeId,
            'envelopeState' => $nextEnvelopeState,
            'nextPartyId' => $nextPartyId,
        ];
    }

    private function deterministicOperationId(string $companyId, string $envelopeId, string $idempotencyKey): string
    {
        $hash = hash('sha256', "workflows.signing.attempts.start\0{$companyId}\0{$envelopeId}\0{$idempotencyKey}");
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
