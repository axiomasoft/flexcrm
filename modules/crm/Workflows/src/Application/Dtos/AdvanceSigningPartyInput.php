<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;

/**
 * Validated input for advancing a signing party strictly after verified Files evidence.
 */
final readonly class AdvanceSigningPartyInput
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const string SHA256_PATTERN = '/\A[0-9a-f]{64}\z/i';
    private const array ALLOWED_OUTCOMES = ['confirmed', 'refused', 'expired'];

    public string $envelopeId;
    public string $partyId;
    public string $attemptId;
    public string $operationId;
    public string $sourceRevisionId;
    public string $sourceDigest;
    public string $outcome;
    public ?string $evidenceId;
    public ?string $reason;

    public function __construct(
        string $envelopeId,
        string $partyId,
        string $attemptId,
        string $operationId,
        string $sourceRevisionId,
        string $sourceDigest,
        string $outcome,
        ?string $evidenceId = null,
        ?string $reason = null,
    ) {
        foreach ([
            'envelopeId' => $envelopeId,
            'partyId' => $partyId,
            'attemptId' => $attemptId,
            'operationId' => $operationId,
            'sourceRevisionId' => $sourceRevisionId,
        ] as $field => $value) {
            if (preg_match(self::UUID_PATTERN, $value) !== 1) {
                throw WorkflowsProblems::fromCode('invalid_signing_advance_input', 422, "{$field} must be a valid UUID.");
            }
        }

        if (preg_match(self::SHA256_PATTERN, $sourceDigest) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_signing_advance_input', 422, 'sourceDigest must be a 64-char hex SHA-256.');
        }

        if (!in_array($outcome, self::ALLOWED_OUTCOMES, true)) {
            throw WorkflowsProblems::fromCode('invalid_signing_advance_input', 422, 'outcome must be confirmed, refused, or expired.');
        }

        if ($outcome === 'confirmed') {
            if ($evidenceId === null || preg_match(self::UUID_PATTERN, $evidenceId) !== 1) {
                throw WorkflowsProblems::fromCode('signing_evidence_required', 422, 'Confirmed signing party transition requires a valid evidenceId.');
            }
        } elseif ($evidenceId !== null && preg_match(self::UUID_PATTERN, $evidenceId) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_signing_advance_input', 422, 'evidenceId must be a valid UUID when provided.');
        }

        $this->envelopeId = strtolower($envelopeId);
        $this->partyId = strtolower($partyId);
        $this->attemptId = strtolower($attemptId);
        $this->operationId = strtolower($operationId);
        $this->sourceRevisionId = strtolower($sourceRevisionId);
        $this->sourceDigest = strtolower($sourceDigest);
        $this->outcome = $outcome;
        $this->evidenceId = $evidenceId !== null ? strtolower($evidenceId) : null;
        $this->reason = $reason !== null ? trim($reason) : null;
    }
}
