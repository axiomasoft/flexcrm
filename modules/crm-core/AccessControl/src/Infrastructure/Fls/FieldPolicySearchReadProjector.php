<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Fls;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Application\Tx1EpochFenceRevalidator;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Search\SearchReadProjectorPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use Illuminate\Contracts\Container\Container;

final class FieldPolicySearchReadProjector implements SearchReadProjectorPort
{
    private const array PERMISSIONS = [
        'company' => 'org.company.view', 'department' => 'org.department.view', 'user' => 'org.member.view',
    ];
    private const array FIELDS = ['id', 'type', 'display_name', 'company_name', 'department_name', 'email', 'phone', 'inn'];

    /** @var array<string, PreparedAuthorization> */
    private array $prepared = [];
    private ?ScopeContext $fencedScope = null;
    private array $fencedTypes = [];

    public function __construct(
        private readonly Container $app,
        private readonly AccessPipelinePort $pipeline,
        private readonly FieldPolicyEnforcerPort $fields,
        private readonly Tx1EpochFenceRevalidator $fence,
        private readonly PgConnectionResolver $connections,
        private readonly OrgTransactionPort $transactions,
    ) {}

    public function allowsQueryField(string $field): bool
    {
        $this->prepared = $this->fencedTypes = [];
        $this->fencedScope = null;
        if ($field !== 'display_name') {
            return false;
        }
        $request = $this->app->make('request');
        $proof = $request->attributes->get(OrgAccessProof::class);
        if (!$proof instanceof OrgAccessProof) {
            return false;
        }
        $types = $request->query->all()['types'] ?? implode(',', array_keys(self::PERMISSIONS));
        if (!is_string($types)) {
            return false;
        }
        foreach (array_intersect_key(self::PERMISSIONS, array_flip(explode(',', $types))) as $type => $permission) {
            if (!$proof->allows($permission)) {
                continue;
            }
            try {
                $this->prepared[$type] = $this->pipeline->prepare($permission, self::FIELDS, query: ['filter' => [$field => '']], collection: true);
            } catch (WireError $error) {
                if ($error->errorCode === 'invalid_query_field' || $error->errorCode === 'authorization_denied') {
                    $this->prepared = [];
                    return false;
                }
                throw $error;
            }
        }

        return $this->prepared !== [];
    }

    public function projectRead(OrgActorContext $actor, array $candidate): ?array
    {
        $type = $candidate['type'] ?? null;
        $auth = is_string($type) ? ($this->prepared[$type] ?? null) : null;
        if ($auth === null || $auth->accountId !== $actor->accountId || $auth->companyId !== $actor->companyId
            || $auth->actorId !== $actor->actorId || $auth->activeRoleId !== $actor->activeRoleId || !is_string($candidate['id'] ?? null)) {
            return null;
        }
        $scope = $this->transactions->scope();
        if ($scope !== $this->fencedScope) {
            $this->fencedScope = $scope;
            $this->fencedTypes = [];
        }
        if (!isset($this->fencedTypes[$type])) {
            $this->fence->revalidate($auth, $this->connections->connection());
            $this->fencedTypes[$type] = true;
        }
        if (!$this->scopeAllows($auth, $type, $candidate['id'], $actor)) {
            return null;
        }

        return array_filter($this->fields->projectRead($auth->fields, $candidate), 'is_string');
    }

    private function scopeAllows(PreparedAuthorization $auth, string $type, string $id, OrgActorContext $actor): bool
    {
        if ($auth->stageScope !== [] || array_diff_key($auth->condition, array_flip(['dept_membership_filter', 'tree_from_all_memberships'])) !== []) {
            return false;
        }
        $db = $auth->connection;
        if (in_array($auth->dataScope, ['own', 'coassignee'], true)) {
            return $type === 'user' && $id === $auth->actorId;
        }
        if (in_array($auth->dataScope, ['company', 'holding_subtree', 'holding_all'], true)) {
            if ($auth->companyScopeIds === []) {
                return false;
            }
            if ($actor->companyMode === 'scoped' || $auth->dataScope === 'holding_all'
                || ($auth->dataScope === 'holding_subtree' && $actor->companyMode === 'holding_subtree')) {
                return true; // P2.7 providers already apply this same visibility set.
            }
            $companyIds = '{'.implode(',', $auth->companyScopeIds).'}';

            return match ($type) {
                'company' => in_array($id, $auth->companyScopeIds, true),
                'department' => $db->table('org.org_departments')->useWritePdo()->where('id', $id)
                    ->whereRaw('company_id = ANY(?::uuid[])', [$companyIds])->exists(),
                'user' => $db->table('org.org_company_members')->useWritePdo()->where('user_id', $id)
                    ->whereRaw('company_id = ANY(?::uuid[])', [$companyIds])->whereNull('deleted_at')->exists(),
                default => false,
            };
        }
        $plan = $auth->departmentPlan;
        if ($plan === [] || $plan['ids'] === [] || !in_array($type, ['department', 'user'], true)) {
            return false;
        }
        $query = $db->table('org.org_departments as d')->useWritePdo()->where('d.company_id', $auth->companyId)->whereNull('d.deleted_at');
        if ($type === 'user') {
            $query->join('org.org_department_members as m', static fn ($join) => $join->on('m.department_id', 'd.id')->on('m.company_id', 'd.company_id'))
                ->where('m.user_id', $id);
        } else {
            $query->where('d.id', $id);
        }
        if ($plan['tree'] && count($plan['ids']) > 500) {
            $query->join('org.org_dept_closure as c', static fn ($join) => $join->on('c.descendant_id', 'd.id')->on('c.company_id', 'd.company_id'))
                ->whereRaw('c.ancestor_id = ANY(?::uuid[])', ['{'.implode(',', $plan['roots']).'}']);
        } else {
            $query->whereRaw('d.id = ANY(?::uuid[])', ['{'.implode(',', $plan['ids']).'}']);
        }

        return $query->exists();
    }
}
