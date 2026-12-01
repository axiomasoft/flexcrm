<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Contracts;

final readonly class TaskSummaryDto
{
    public function __construct(public string $id, public string $type, public string $title) {}
}
