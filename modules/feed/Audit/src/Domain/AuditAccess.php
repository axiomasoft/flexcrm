<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Domain;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeContext;

/** Request attribute produced by the Audit cell's verified identity and org admission boundary. */
final readonly class AuditAccess
{
    public string $actorId;
    public string $companyId;

    /**
     * @param list<string> $capabilities
     * @param array<string, int|string|null>|null $wireClaims
     */
    public function __construct(
        public ScopeContext $scope,
        public array $capabilities,
        public ?array $wireClaims = null,
    ) {
        AuditScope::requireBound($scope);
        if ($scope->scopeMode->isSystem()
            || $scope->actorId === null
            || $scope->scopeId === null
            || !AuditRedactor::uuid($scope->actorId)
            || !AuditRedactor::uuid($scope->activeRoleId)
            || !in_array('audit', $scope->searchPath->schemas, true)
            || !in_array($scope->scopeId, $scope->visibleScopeIds, true)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'audit.access_denied', 'Audit access denied.');
        }
        $this->actorId = $scope->actorId;
        $this->companyId = $scope->scopeId;
    }

    public function require(string $capability): void
    {
        if (!in_array($capability, $this->capabilities, true)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'audit.access_denied', 'Audit capability denied.');
        }
    }
}
