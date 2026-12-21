<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Dtos;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\WireError;
use Illuminate\Support\Str;

final readonly class RecordSigningEvidenceInput
{
    /**
     * @param array{nodeId: string, revisionKind: 'file'|'document', revisionId: string} $sourceRef
     * @param ?array{nodeId: string, revisionId: string} $artifactRef
     */
    public function __construct(
        public string $operationId,
        public string $envelopeRef,
        public string $attemptRef,
        public string $receiptRef,
        public string $partyRef,
        public string $profileRef,
        public int $profileVersion,
        public array $sourceRef,
        public string $sourceDigest,
        public ?array $artifactRef,
        public ?string $artifactDigest,
        public string $verificationPolicy = 'signing.evidence.v1',
        public ?string $receivedAt = null,
    ) {}

    public static function fromPayload(object $payload): self
    {
        $allowed = [
            'operationId',
            'envelopeRef',
            'attemptRef',
            'receiptRef',
            'partyRef',
            'profileRef',
            'profileVersion',
            'sourceRef',
            'sourceDigest',
            'artifactRef',
            'artifactDigest',
            'verificationPolicy',
            'receivedAt',
        ];
        if (array_diff(array_keys((array) $payload), $allowed) !== []) {
            throw new WireError('invalid_signing_evidence_request', 422, 'Unexpected fields in signing evidence request.');
        }

        $operationId = self::requireUuid($payload->operationId ?? null, 'operationId');
        $envelopeRef = self::requireUuid($payload->envelopeRef ?? null, 'envelopeRef');
        $attemptRef = self::requireUuid($payload->attemptRef ?? null, 'attemptRef');
        $receiptRef = self::requireUuid($payload->receiptRef ?? null, 'receiptRef');
        $partyRef = self::requireUuid($payload->partyRef ?? null, 'partyRef');
        $profileRef = self::requireUuid($payload->profileRef ?? null, 'profileRef');

        $profileVersion = $payload->profileVersion ?? null;
        if (!is_int($profileVersion) || $profileVersion < 1) {
            throw new WireError('invalid_signing_evidence_request', 422, 'Invalid profileVersion.');
        }

        $sourceRaw = $payload->sourceRef ?? null;
        if (!is_object($sourceRaw) || array_diff(array_keys((array) $sourceRaw), ['nodeId', 'revisionKind', 'revisionId']) !== []) {
            throw new WireError('invalid_signing_evidence_request', 422, 'Invalid sourceRef.');
        }
        $revisionKind = $sourceRaw->revisionKind ?? null;
        if (!in_array($revisionKind, ['file', 'document'], true)) {
            throw new WireError('invalid_signing_evidence_request', 422, 'Invalid sourceRef.revisionKind.');
        }
        $sourceRef = [
            'nodeId' => self::requireUuid($sourceRaw->nodeId ?? null, 'sourceRef.nodeId'),
            'revisionKind' => $revisionKind,
            'revisionId' => self::requireUuid($sourceRaw->revisionId ?? null, 'sourceRef.revisionId'),
        ];
        $sourceDigest = self::requireDigest($payload->sourceDigest ?? null, 'sourceDigest');

        $hasArtifactRef = property_exists($payload, 'artifactRef') && $payload->artifactRef !== null;
        $hasArtifactDigest = property_exists($payload, 'artifactDigest') && $payload->artifactDigest !== null;
        if ($hasArtifactRef !== $hasArtifactDigest) {
            throw new WireError('invalid_signing_evidence_request', 422, 'artifactRef and artifactDigest must be provided together.');
        }

        $artifactRef = null;
        $artifactDigest = null;
        if ($hasArtifactRef) {
            $artifactRaw = $payload->artifactRef;
            if (!is_object($artifactRaw) || array_diff(array_keys((array) $artifactRaw), ['nodeId', 'revisionId']) !== []) {
                throw new WireError('invalid_signing_evidence_request', 422, 'Invalid artifactRef.');
            }
            $artifactRef = [
                'nodeId' => self::requireUuid($artifactRaw->nodeId ?? null, 'artifactRef.nodeId'),
                'revisionId' => self::requireUuid($artifactRaw->revisionId ?? null, 'artifactRef.revisionId'),
            ];
            $artifactDigest = self::requireDigest($payload->artifactDigest, 'artifactDigest');
        }

        $policy = $payload->verificationPolicy ?? 'signing.evidence.v1';
        if (!is_string($policy) || strlen($policy) < 1 || strlen($policy) > 96) {
            throw new WireError('invalid_signing_evidence_request', 422, 'Invalid verificationPolicy.');
        }

        $receivedAt = null;
        if (property_exists($payload, 'receivedAt') && $payload->receivedAt !== null) {
            if (!is_string($payload->receivedAt) || strtotime($payload->receivedAt) === false) {
                throw new WireError('invalid_signing_evidence_request', 422, 'Invalid receivedAt.');
            }
            $receivedAt = $payload->receivedAt;
        }

        return new self(
            operationId: $operationId,
            envelopeRef: $envelopeRef,
            attemptRef: $attemptRef,
            receiptRef: $receiptRef,
            partyRef: $partyRef,
            profileRef: $profileRef,
            profileVersion: $profileVersion,
            sourceRef: $sourceRef,
            sourceDigest: $sourceDigest,
            artifactRef: $artifactRef,
            artifactDigest: $artifactDigest,
            verificationPolicy: $policy,
            receivedAt: $receivedAt,
        );
    }

    public function canonicalInputDigest(): string
    {
        $canonical = [
            'attemptRef' => $this->attemptRef,
            'envelopeRef' => $this->envelopeRef,
            'operationId' => $this->operationId,
            'partyRef' => $this->partyRef,
            'profileRef' => $this->profileRef,
            'profileVersion' => $this->profileVersion,
            'receiptRef' => $this->receiptRef,
            'sourceDigest' => $this->sourceDigest,
            'sourceRef' => $this->sourceRef,
        ];
        if ($this->artifactRef !== null && $this->artifactDigest !== null) {
            $canonical['artifactDigest'] = $this->artifactDigest;
            $canonical['artifactRef'] = $this->artifactRef;
        }

        return hash('sha256', (new JcsCanonicalizer())->canonicalize(json_encode($canonical, JSON_THROW_ON_ERROR)));
    }

    private static function requireUuid(mixed $value, string $field): string
    {
        if (!is_string($value) || !Str::isUuid($value)) {
            throw new WireError('invalid_signing_evidence_request', 422, 'Invalid '.$field.'.');
        }

        return strtolower($value);
    }

    private static function requireDigest(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match('/\A[0-9a-f]{64}\z/', $value) !== 1) {
            throw new WireError('invalid_signing_evidence_request', 422, 'Invalid '.$field.'.');
        }

        return $value;
    }
}
