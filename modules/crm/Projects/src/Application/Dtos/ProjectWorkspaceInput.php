<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Dtos;

final readonly class ProjectWorkspaceInput
{
    public function __construct(public string $id) {}
}
