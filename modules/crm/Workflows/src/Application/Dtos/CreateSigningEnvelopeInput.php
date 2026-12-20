<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;

final readonly class CreateSigningEnvelopeInput
{
    /**
     * @param array{kind: string, id: string} $subjectRef
     * @param list<array{identityRef: string, ordinal: int, authorityRef: string, required?: bool}> $parties
     */
    public function __construct(
        public string $workflowInstanceId,
        public string $legalEntityRef,
        public string $nodeId,
        public string $revisionKind,
        public string $revisionRef,
        public string $digest,
        public int $routeVersion,
        public array $parties,
        public array $subjectRef,
        public ?string $supersedesId = null,
    ) {
        if (!self::isUuid($workflowInstanceId)
            || !self::isUuid($legalEntityRef)
            || !self::isUuid($nodeId)
            || !in_array($revisionKind, ['file', 'document'], true)
            || !self::isUuid($revisionRef)
            || preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1
            || $routeVersion < 1
            || ($supersedesId !== null && !self::isUuid($supersedesId))) {
            throw WorkflowsProblems::fromCode('validation_failed', 422, 'Invalid signing envelope input.');
        }

        if (count($subjectRef) !== 2
            || !in_array($subjectRef['kind'] ?? null, ['contract', 'personnel_case'], true)
            || !self::isUuid($subjectRef['id'] ?? null)) {
            throw WorkflowsProblems::fromCode('validation_failed', 422, 'Invalid signing subject reference.');
        }

        if ($parties === [] || count($parties) > 20) {
            throw WorkflowsProblems::fromCode('validation_failed', 422, 'Signing envelope requires between 1 and 20 parties.');
        }

        $seen = [];
        foreach ($parties as $party) {
            if (!is_array($party)
                || array_diff(array_keys($party), ['identityRef', 'ordinal', 'authorityRef', 'required']) !== []
                || !self::isUuid($party['identityRef'] ?? null)
                || !is_int($party['ordinal'] ?? null)
                || $party['ordinal'] < 1
                || !is_string($party['authorityRef'] ?? null)
                || strlen($party['authorityRef']) < 1
                || strlen($party['authorityRef']) > 256
                || (array_key_exists('required', $party) && !is_bool($party['required']))) {
                throw WorkflowsProblems::fromCode('validation_failed', 422, 'Invalid signing party entry.');
            }
            $pair = $party['ordinal'].':'.strtolower($party['identityRef']);
            if (isset($seen[$pair])) {
                throw WorkflowsProblems::fromCode('validation_failed', 422, 'Duplicate signing party ordinal and identity.');
            }
            $seen[$pair] = true;
        }
    }

    /**
     * Canonical payload used for JCS idempotency digest computation.
     *
     * @return array<string, mixed>
     */
    public function canonicalPayload(): array
    {
        $normalizedParties = [];
        foreach ($this->parties as $party) {
            $normalizedParties[] = [
                'identityRef' => strtolower($party['identityRef']),
                'ordinal' => $party['ordinal'],
                'authorityRef' => $party['authorityRef'],
                'required' => $party['required'] ?? true,
            ];
        }
        usort($normalizedParties, static fn (array $a, array $b): int =>
            [$a['ordinal'], $a['identityRef']] <=> [$b['ordinal'], $b['identityRef']]);

        return [
            'workflowInstanceId' => strtolower($this->workflowInstanceId),
            'legalEntityRef' => strtolower($this->legalEntityRef),
            'nodeId' => strtolower($this->nodeId),
            'revisionKind' => $this->revisionKind,
            'revisionRef' => strtolower($this->revisionRef),
            'digest' => $this->digest,
            'routeVersion' => $this->routeVersion,
            'supersedesId' => $this->supersedesId !== null ? strtolower($this->supersedesId) : null,
            'subjectRef' => [
                'kind' => $this->subjectRef['kind'],
                'id' => strtolower($this->subjectRef['id']),
            ],
            'parties' => $normalizedParties,
        ];
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) === 1;
    }
}
