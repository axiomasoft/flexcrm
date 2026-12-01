<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Services;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\WorkflowFieldPaths;
use FlexCrm\Modules\DynamicProcesses\Domain\SmartProcess\SmartProcessProblem;
use LogicException;

final readonly class SmartProcessAccess
{
    public const string FEATURE = 'attributes.entities.custom_create';

    public function __construct(
        private AccessPipelinePort $access,
        private FieldPolicyEnforcerPort $fields,
        private ScopedDatabasePort $database,
    ) {}

    public function prepare(string $permission, ?array $input = null, array $schema = [], ?array $facts = null, bool $collection = false): PreparedAuthorization
    {
        if ($this->database->isActive()) {
            throw new LogicException('Smart Process authorization must run at transaction level zero.');
        }
        $paths = array_values(array_unique([...$schema, ...WorkflowFieldPaths::input($input ?? [])]));

        return $this->access->prepare($permission, $paths, feature: self::FEATURE, input: $input, resource: $facts, collection: $collection);
    }

    public function scopedRead(Closure $work): mixed
    {
        return $this->database->run(function () use ($work): mixed {
            $scope = $this->database->scope();
            if ($scope->scopeId === null || $scope->actorId === null || !in_array($scope->scopeId, $scope->visibleScopeIds, true)) {
                throw new SmartProcessProblem('authorization_denied', 403);
            }

            return $work($this->database->connection(), $scope->scopeId, $scope->actorId);
        });
    }

    public function run(PreparedAuthorization $auth, Closure $work): mixed
    {
        return $this->access->execute($auth, $work);
    }

    public function requireCompanyScope(PreparedAuthorization $auth): void
    {
        if (!in_array($auth->dataScope, ['company', 'holding_all', 'holding_subtree'], true) || $auth->stageScope !== []
            || $auth->condition !== [] || !in_array($auth->companyId, $auth->companyScopeIds, true)) {
            throw new SmartProcessProblem('authorization_denied', 403);
        }
    }

    public function project(PreparedAuthorization $auth, array $row): array
    {
        return $this->fields->projectRead($auth->fields, $row);
    }
}
