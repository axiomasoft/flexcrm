<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use FlexCrm\Modules\Access\Application\Ports\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;

final readonly class ListAssignmentsAction
{
    public function __construct(
        private AccessPipeline $pipeline,
        private RoleAssignmentRepository $assignments,
    ) {}

    /** @param list<string> $fields */
    public function execute(array $fields, int $limit, ?string $after): array
    {
        $auth = $this->pipeline->prepare('access.assignment.manage', $fields);

        return $this->pipeline->execute($auth, fn (object $db): array =>
            $this->assignments->paginateAssignments($db, $auth->companyId, $limit, $after) + ['policy' => $auth->fields]);
    }
}
