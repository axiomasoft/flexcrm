<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Application\Dtos\ProjectProjectionInput;
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\ProjectProjectionRepository;

/** Internal FK projection. The Projects owner holds the canonical row lock until commit. */
final readonly class ProjectProjectionAction
{
    public const string WRITE_GUARD = 'tasks.project.write_guard';

    public function __construct(
        private ScopedDatabasePort $db,
        private ProjectProjectionRepository $records,
        private ?\Closure $guard = null,
    ) {}

    public function withWrite(string $company, string $actor, string $project, callable $work): mixed
    {
        // Both task entry points own TX1. Hold the Projects lock on that same connection.
        if (!$this->guard || !$this->db->isActive() || $this->db->scope()->scopeId !== $company
            || $this->db->scope()->actorId !== $actor) {
            throw new DomainProblem(ProblemCategory::Authorization, 'tasks.project_unavailable', 'Project owner is unavailable.');
        }
        ($this->guard)($this->db->connection(), $company, $actor, $project);
        $row = $this->read($company, [$project])[$project] ?? null;
        if (!$row || $row->status !== 'active') {
            throw new DomainProblem(ProblemCategory::Conflict, 'tasks.projection_missing', 'Project projection is unavailable.');
        }

        return $work();
    }

    /** Called under the canonical project lock before a destructive command leaves CRM. */
    public function assertDeletable(string $company, string $project): void
    {
        if (!$this->db->isActive() || $this->db->scope()->scopeId !== $company) {
            throw new DomainProblem(ProblemCategory::Authorization, 'projects.invalid_projection_scope', 'Project scope mismatch.');
        }

        $this->records->assertDeletable($this->db->connection(), $company, $project);
    }

    public function execute(ProjectProjectionInput $in): void
    {
        if (!$this->db->isActive() || $this->db->scope()->scopeId !== $in->companyId) {
            throw new DomainProblem(ProblemCategory::Authorization, 'projects.invalid_projection_scope', 'Project scope mismatch.');
        }

        $this->records->apply($this->db->connection(), $in);
    }

    /** @param list<string> $ids */
    public function read(string $company, array $ids): array
    {
        if (!$this->db->isActive() || $this->db->scope()->scopeId !== $company) {
            throw new DomainProblem(ProblemCategory::Authorization, 'projects.invalid_projection_scope', 'Project scope mismatch.');
        }

        return $this->records->read($this->db->connection(), $company, $ids);
    }
}
