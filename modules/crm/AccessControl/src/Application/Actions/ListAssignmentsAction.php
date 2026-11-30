<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Actions;

use FlexCrm\Modules\AccessControl\Application\Ports\RoleAssignmentRepositoryPort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;

final readonly class ListAssignmentsAction
{
    public function __construct(
        private AccessPipelinePort $pipeline,
        private RoleAssignmentRepositoryPort $assignments,
    ) {}

    /** @param list<string> $fields */
    public function execute(array $fields, int $limit, ?string $after): array
    {
        $auth = $this->pipeline->prepare('access.assignment.manage', $fields);

        return $this->pipeline->execute($auth, fn (object $db): array =>
            $this->assignments->paginateAssignments($db, $auth->companyId, $limit, $after) + ['policy' => $auth->fields]);
    }
}
