<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class ReceiveSiteRequestInput
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const array ALLOWED_DUPLICATE_POLICIES = ['create_new', 'merge', 'skip'];
    private const array ALLOWED_PROJECTED_FIELDS = [
        'title',
        'contact_name',
        'contact_email',
        'contact_phone',
        'company_title',
        'company_inn',
        'comment',
        'utm_source',
        'utm_medium',
        'utm_campaign',
    ];

    /**
     * @param array<string, mixed> $projectedFields
     * @param array<string, mixed> $consent
     */
    public function __construct(
        public string $companyId,
        public string $requestId,
        public string $operationId,
        public string $sourceRef,
        public string $title,
        public array $projectedFields,
        public array $consent,
        public string $duplicatePolicy = 'create_new',
        public ?string $assigneeQueueRef = null,
        public ?string $pipelineId = null,
        public ?string $actorId = null,
    ) {
        if (preg_match(self::UUID_PATTERN, $companyId) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sales.company_id_invalid', 'Invalid companyId.');
        }
        if (preg_match(self::UUID_PATTERN, $requestId) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sales.request_id_invalid', 'Invalid pre-allocated requestId.');
        }
        if (preg_match(self::UUID_PATTERN, $operationId) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sales.operation_id_invalid', 'Invalid operationId.');
        }
        if (trim($sourceRef) === '' || strlen($sourceRef) > 255) {
            throw new DomainProblem(ProblemCategory::Validation, 'sales.source_ref_invalid', 'sourceRef must be a non-empty string.');
        }
        if (trim($title) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'sales.title_invalid', 'Request title must not be empty.');
        }
        if (!in_array($duplicatePolicy, self::ALLOWED_DUPLICATE_POLICIES, true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'sales.duplicate_policy_invalid', 'Unsupported duplicate policy.');
        }
    }

    /** @return array<string, string> */
    public function sanitizedFields(): array
    {
        $clean = [];
        foreach ($this->projectedFields as $key => $value) {
            if (!is_string($key) || !in_array($key, self::ALLOWED_PROJECTED_FIELDS, true)) {
                continue;
            }
            if (is_scalar($value)) {
                $clean[$key] = trim((string) $value);
            }
        }

        return $clean;
    }

    public function canonicalInputHash(): string
    {
        $fields = $this->sanitizedFields();
        ksort($fields);
        $consent = $this->consent;
        ksort($consent);
        $payload = [
            'companyId' => strtolower($this->companyId),
            'requestId' => strtolower($this->requestId),
            'sourceRef' => $this->sourceRef,
            'title' => trim($this->title),
            'projectedFields' => $fields,
            'consent' => $consent,
            'duplicatePolicy' => $this->duplicatePolicy,
            'assigneeQueueRef' => $this->assigneeQueueRef,
            'pipelineId' => $this->pipelineId,
        ];

        return 'jcs-sha256-v1:'.hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
