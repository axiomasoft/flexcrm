<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Dtos;

use FlexCrm\Modules\Access\Application\Validation\AccessCheckValidator;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;

final readonly class ExplainObjectAccessInput
{
    private function __construct(
        public string $subject,
        public string $role,
        public array $check,
    ) {}

    public static function fromQuery(array $query, string $actor, string $activeRole): self
    {
        $subject = AccessCheckValidator::uuidV7($query['subject_id'] ?? $actor);
        if ($subject !== $actor && !isset($query['role_id'])) {
            throw AccessControlProblems::fromCode('validation_failed', 422);
        }
        $role = AccessCheckValidator::uuidV7($query['role_id'] ?? $activeRole);
        $field = isset($query['field']) ? AccessCheckValidator::field($query['field']) : null;
        unset($query['subject_id'], $query['role_id'], $query['field']);
        $check = AccessCheckValidator::check($query, batch: true);

        return new self($subject, $role, $check + ['field' => $field]);
    }
}
