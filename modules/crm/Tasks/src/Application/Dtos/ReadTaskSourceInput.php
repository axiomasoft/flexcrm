<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use Ramsey\Uuid\Uuid;

final readonly class ReadTaskSourceInput
{
    public function __construct(public string $id)
    {
        if (strlen($id) !== 36 || !Uuid::isValid($id)) {
            throw TaskRuleViolation::invalidInput('Invalid task ID.');
        }
    }
}
