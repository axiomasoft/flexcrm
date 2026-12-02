<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Erasure;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Audit\Application\Erasure\Services\SubjectErasureOrchestrator;
use Ramsey\Uuid\Uuid;

final readonly class ErasureRequest
{
    public function __construct(
        public string $key,
        public string $subjectId,
        public string $subjectType,
        public string $mode,
    ) {
        if (preg_match('/\A[A-Za-z0-9_.:-]{1,96}\z/', $key) !== 1 || !Uuid::isValid($subjectId)
            || strtolower($subjectId) !== $subjectId
            || $subjectId === SubjectErasureOrchestrator::DELETED_USER
            || !in_array($subjectType, ['user', 'external_contact'], true)
            || !in_array($mode, ['anonymize_business_context', 'full_purge'], true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_erasure_request', 'Invalid erasure request.');
        }
    }

    public static function from(string $key, array $input): self
    {
        if (count($input) !== 3 || !is_string($input['subject_id'] ?? null) || !is_string($input['subject_type'] ?? null)
            || !is_string($input['erasure_mode'] ?? null)) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_erasure_request', 'Invalid erasure request.');
        }

        return new self($key, $input['subject_id'], $input['subject_type'], $input['erasure_mode']);
    }
}
