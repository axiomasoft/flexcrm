<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application;

use AzGuard\AzGuard;
use AzGuard\Authorization\Internal\Authorizer;
use AzGuard\Kernel\Identity\SubjectRef;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\AccessControl\Domain\DataScope;
use FlexCrm\Modules\AccessControl\Domain\FieldPolicyMode;
use FlexCrm\Modules\AccessControl\Domain\PermissionKeyValidator;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\FlexCrmAccessContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

final readonly class RoleAdministrationService
{
    private const string ASSIGNMENTS = 'access.acc_user_role_assignments';

    public function __construct(
        private AccessPipelinePort $pipeline,
        private FlexCrmAccessContext $context,
        private Tx1EpochFenceRevalidator $fence,
        private AzGuard $azguard,
        private Authorizer $authorizer,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true),
        private WireCommandStore $commands = new WireCommandStore('org', 'org_rest_wire_commands', false),
    ) {}

    public function roles(array $fields, ?string $id = null): array
    {
        $auth = $this->pipeline->prepare('access.role.view', $fields);
        return $this->pipeline->execute($auth, function (ConnectionInterface $db) use ($auth, $id): array {
            $roles = $this->roleQuery($db, $auth->companyId)->whereNull('deleted_at')->orderByDesc('is_system')->orderBy('code');
            if ($id === null) {
                return ['roles' => $roles->get()->all(), 'policy' => $auth->fields];
            }
            $role = $this->role($db, $auth->companyId, $id, false);
            return ['role' => $role, 'permissions' => array_values($this->matrix($db, $role->id)), 'policy' => $auth->fields];
        });
    }

    public function assignments(array $fields, int $limit, ?string $after): array
    {
        $auth = $this->pipeline->prepare('access.assignment.manage', $fields);
        return $this->pipeline->execute($auth, static function (ConnectionInterface $db) use ($auth, $limit, $after): array {
            $rows = $db->table(self::ASSIGNMENTS)->where('company_id', $auth->companyId)->whereNull('revoked_at')
                ->when($after !== null, static fn (Builder $q) => $q->where('id', '>', $after))
                ->orderBy('id')->limit($limit + 1)->get()->all();
            $page = array_slice($rows, 0, $limit);

            return ['data' => $page, 'next_cursor' => count($rows) > $limit ? $page[$limit - 1]->id : null, 'policy' => $auth->fields];
        });
    }

    public function authorizeChange(string $operation): PreparedAuthorization
    {
        $capability = in_array($operation, ['grant', 'revoke'], true) ? 'access.assignment.manage' : 'access.role.manage';

        return $this->pipeline->prepare($capability, [], input: []);
    }

    public function change(PreparedAuthorization $auth, WireCall $call, string $operation, string $id, array $input): WireResult
    {
        $db = $auth->connection;
        SixStageAccessPipeline::assertOutsideTransaction($db);
        $initial = $this->pipeline->execute($auth, fn (): array => $this->load($db, $auth, $operation, $id, $input, false));
        $licensed = [];
        // Evaluating delegated grants may use entitlement or authorization caches. Do this at Tx0.
        if (in_array($operation, ['clone', 'permissions', 'grant'], true)) {
            foreach ($initial['matrix'] as $permission => $grant) {
                if ($grant['effect'] === 'allow') {
                    try {
                        $grantAuth = $this->pipeline->prepare($permission, [], AccessExplainService::featureFor($permission), collection: true);
                        if ($grantAuth->policyEpoch === $auth->policyEpoch && !$grantAuth->staleEntitlements
                            && $grantAuth->roleRevision === $auth->roleRevision && $grantAuth->accessEpoch === $auth->accessEpoch
                            && $grantAuth->orgScopeEpoch === $auth->orgScopeEpoch && $grantAuth->sessionEpoch === $auth->sessionEpoch) {
                            $licensed[$permission] = true;
                        }
                    } catch (WireError $error) {
                        if ($error->status !== 403) {
                            throw $error;
                        }
                    }
                }
            }
        }
        $this->guard($auth, $operation, $initial, $licensed);
        $panel = $this->azguard->panel('crm');

        return $this->context->within(function () use ($auth, $call, $operation, $id, $input, $initial, $licensed, $db, $panel): WireResult {
            $this->context->admitPreparedMutation($auth);

            return $this->authorizer->withinAuthorityTransaction($panel->definition(),
                function () use ($auth, $call, $operation, $id, $input, $initial, $licensed, $db, $panel): WireResult {
                    $this->commands->tryLock($db, $call);
                    $this->fence->revalidate($auth, $db);
                    $previous = $this->commands->observeReplay($db, $call);
                    if ($previous !== null) {
                        return $previous;
                    }
                    $current = $this->load($db, $auth, $operation, $id, $input, true);
                    if ($current != $initial) {
                        throw new WireError('authorization_changed', 409, 'The role or policy changed during authorization.', true);
                    }
                    $this->guard($auth, $operation, $current, $licensed);
                    $alreadyApplied = ($operation === 'archive' && $current['target']->is_archived)
                        || ($operation === 'revoke' && $current['assignment']->revoked_at !== null);
                    [$result, $payload, $eventType] = $alreadyApplied ? [WireResult::applied((object) ['status' => 204]), null, null]
                        : $this->persist($db, $auth, $call, $operation, $current, $input);
                    if ($payload !== null) {
                        $this->azguard->actingAs(SubjectRef::of($auth->principalType, $auth->principalId), $panel->touch(...));
                        $this->publish($db, $auth, $call, $payload, $eventType);
                    }
                    $this->commands->remember($db, $call, $result);
                    return $result;
                },
            );
        });
    }

    private function load(ConnectionInterface $db, PreparedAuthorization $auth, string $op, string $id, array $input, bool $lock): array
    {
        $actor = $this->role($db, $auth->companyId, $auth->activeRoleId, $lock);
        $assignment = null;
        if ($op === 'revoke') {
            $query = $db->table(self::ASSIGNMENTS)->where('id', $id)->where('company_id', $auth->companyId);
            if ($lock) {
                $query->lock('FOR UPDATE NOWAIT');
            }
            $assignment = $query->first()
                ?? throw new WireError('resource_not_found', 404, 'The role assignment is unavailable.');
            $id = $assignment->role_id;
        }
        $target = $this->role($db, $auth->companyId, $id, $lock, in_array($op, ['permissions', 'archive'], true), in_array($op, ['archive', 'revoke'], true));
        $ceiling = $input['scope_ceiling'] ?? $target->scope_ceiling;
        $matrix = match ($op) {
            'permissions' => array_column($input['permissions'], null, 'permission_key'),
            'clone', 'grant' => $this->matrix($db, $target->id),
            default => [],
        };
        $policyQuery = $db->table('org.org_entitlement_cache')->where('id', 1)->where('account_id', $auth->accountId)
            ->where('policy_epoch', $auth->policyEpoch)->whereRaw('expires_at > pg_catalog.clock_timestamp()');
        if ($lock) {
            $policyQuery->lock('FOR SHARE NOWAIT');
        }
        $policy = $policyQuery->first(['policy_epoch', 'payload_jcs', 'ed25519_sig', 'key_id']);
        if ($policy === null) {
            throw new WireError('entitlement_snapshot_stale', 503, 'The authorization policy is unavailable.', true);
        }

        return compact('actor', 'target', 'matrix', 'ceiling', 'assignment', 'policy') + ['actor_matrix' => $this->matrix($db, $actor->id)];
    }

    private function guard(PreparedAuthorization $auth, string $op, array $state, array $licensed): void
    {
        [$target, $actor] = [$state['target'], $state['actor']];
        if (in_array($op, ['permissions', 'archive'], true)) {
            self::assertMutable((bool) $target->is_system, $target->id === $auth->activeRoleId, $op === 'permissions');
        }
        if (in_array($op, ['grant', 'revoke'], true)) {
            self::assertHierarchy((int) $actor->hierarchy_rank, (int) $target->hierarchy_rank);
        }
        if (in_array($op, ['clone', 'permissions', 'grant'], true)) {
            self::assertCeilings($actor->scope_ceiling, $state['ceiling'], $state['actor_matrix'], $state['matrix'], $licensed);
        }
    }

    public static function assertMutable(bool $system, bool $active, bool $editing): void
    {
        if ($active && $editing) {
            self::deny('role_self_escalation_forbidden');
        }
        if ($system) {
            self::deny('system_role_immutable');
        }
    }

    public static function assertHierarchy(int $actorRank, int $targetRank): void
    {
        if ($targetRank < $actorRank) {
            self::deny('hierarchy_rank_escalation_forbidden');
        }
    }

    public static function assertCeilings(string $actorCeiling, string $targetCeiling, array $actor, array $target, array $licensed): void
    {
        $scope = DataScope::from($targetCeiling)->rank();
        if ($scope > DataScope::from($actorCeiling)->rank()) {
            self::deny('scope_ceiling_exceeded');
        }
        foreach ($target as $key => $grant) {
            if (!PermissionKeyValidator::isValid($key)) {
                throw new WireError('validation_failed', 422, 'Only concrete permission names are accepted.');
            }
            $rank = DataScope::from($grant['data_scope'])->rank();
            if ($rank > $scope) {
                self::deny('scope_ceiling_exceeded');
            }
            if ($grant['effect'] === 'deny') {
                continue;
            }
            $boundary = $actor[$key] ?? null;
            if (!isset($licensed[$key]) || $boundary === null || $boundary['effect'] !== 'allow') {
                self::deny('permission_ceiling_exceeded');
            }
            if ($rank > DataScope::from($boundary['data_scope'])->rank()
                || ($boundary['stage_scope'] !== [] && $grant['stage_scope'] != $boundary['stage_scope'])
                || ($boundary['condition'] !== [] && $grant['condition'] != $boundary['condition'])) {
                self::deny('scope_ceiling_exceeded');
            }
            self::assertFields($boundary['field_policy'], $grant['field_policy']);
        }
    }

    private static function assertFields(array $actor, array $target): void
    {
        // A change to globs cannot be proven narrower by comparing a finite set of named paths.
        if (($actor['patterns'] ?? []) !== ($target['patterns'] ?? [])
            || FieldPolicyMode::from($target['default_mode'] ?? 'hidden')->rank()
                > FieldPolicyMode::from($actor['default_mode'] ?? 'hidden')->rank()
            || array_diff($actor['explicit_deny'] ?? [], $target['explicit_deny'] ?? []) !== []) {
            self::deny('field_policy_ceiling_exceeded');
        }
        $paths = array_values(array_unique([...array_keys($actor['fields'] ?? []), ...array_keys($target['fields'] ?? [])]));
        $left = ResolvedFieldPolicy::resolve($paths, $actor);
        $right = ResolvedFieldPolicy::resolve($paths, $target);
        foreach ($right->rules as $path => $rule) {
            if (ResolvedFieldPolicy::intersectRules($left->rules[$path], $rule) != $rule) {
                self::deny('field_policy_ceiling_exceeded');
            }
        }
    }

    private function persist(ConnectionInterface $db, PreparedAuthorization $auth, WireCall $call, string $op, array $state, array $input): array
    {
        $role = $state['target'];
        $company = $auth->companyId;
        $now = $db->raw('pg_catalog.clock_timestamp()');
        if (in_array($op, ['grant', 'revoke'], true)) {
            $assignment = $state['assignment'];
            $user = $assignment?->principal_id ?? $input['user_id'];
            $type = $assignment?->principal_type ?? 'user';
            $lock = $db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', ['access:user:'.$user], false);
            if ($lock !== true) {
                throw new WireError('command_in_progress', 409, 'An access change is in progress.', true);
            }
            $id = $assignment?->id ?? $call->operationId;
            if ($op === 'grant') {
                $member = $db->table('org.org_company_members as m')->join('org.org_users as u', 'u.id', '=', 'm.user_id')
                    ->where('m.company_id', $company)->where('m.user_id', $user)->whereNull('m.deleted_at')
                    ->whereNull('u.deleted_at')->where('u.status', 'active')->lock('FOR SHARE OF m NOWAIT')->first(['u.id']);
                if ($member === null) {
                    self::deny('membership_revoked');
                }
                $department = $input['department_id'] ?? null;
                if ($department !== null && !$db->table('org.org_departments')->where('id', $department)
                    ->where('company_id', $company)->whereNull('deleted_at')->exists()) {
                    throw new WireError('resource_not_found', 404, 'The department is unavailable.');
                }
                $db->table(self::ASSIGNMENTS)->insert([
                    'id' => $id, 'company_id' => $company, 'principal_type' => $type, 'principal_id' => $user,
                    'role_id' => $role->id, 'department_id' => $department, 'granted_by_principal_id' => $auth->principalId,
                    'is_default' => $input['is_default'] ?? false,
                ]);
            } else {
                $db->table(self::ASSIGNMENTS)->where('id', $id)->whereNull('revoked_at')
                    ->update(['is_default' => false, 'revoked_at' => $now, 'updated_at' => $now]);
            }
            $epoch = (int) $db->table('access.acc_epoch_fence')->where('company_id', $company)
                ->where('principal_type', $type)->where('principal_id', $user)->value('access_epoch');
            $payload = ['company_id' => $company, 'user_id' => $user, 'role_id' => $role->id, 'assignment_id' => $id, 'access_epoch' => $epoch];
            $result = $op === 'grant' ? WireResult::applied((object) ['status' => 201, 'body' => $payload]) : WireResult::applied((object) ['status' => 204]);
            return [$result, $payload, $op === 'grant' ? 'access.assignment.granted' : 'access.assignment.revoked'];
        }

        $id = $role->id;
        if ($op === 'clone') {
            $id = $call->operationId;
            $db->table('access.acc_roles')->insert([
                'id' => $id, 'company_id' => $company, 'code' => $input['code'], 'name' => $input['name'],
                'scope_ceiling' => $state['ceiling'], 'cloned_from_role_id' => $role->id,
                'hierarchy_rank' => max((int) $role->hierarchy_rank, (int) $state['actor']->hierarchy_rank),
            ]);
        } elseif ($op === 'archive') {
            $db->table('access.acc_roles')->where('id', $id)->update(['is_archived' => true]);
        } else {
            $db->table('access.acc_role_permissions')->where('role_id', $id)->delete();
            $db->table('access.acc_roles')->where('id', $id)->update(['scope_ceiling' => $state['ceiling']]);
        }
        if ($op !== 'archive') {
            $this->replaceMatrix($db, $id, $company, $state['matrix']);
        }
        if ($op === 'permissions') {
            $db->statement(<<<'SQL'
            UPDATE access.acc_epoch_fence f SET access_epoch = f.access_epoch + 1, updated_at = pg_catalog.clock_timestamp()
            WHERE f.company_id = ? AND EXISTS (
                SELECT 1 FROM access.acc_user_role_assignments a WHERE a.company_id = f.company_id AND a.role_id = ?
                    AND a.principal_type = f.principal_type AND a.principal_id = f.principal_id AND a.revoked_at IS NULL
            )
            SQL, [$company, $id]);
        }
        $fence = $db->table('access.acc_epoch_fence')->where('company_id', $company)
            ->where('principal_type', $auth->principalType)->where('principal_id', $auth->principalId);
        $fence->increment('access_epoch', 1, ['updated_at' => $now]);
        $epoch = (int) $fence->value('access_epoch');
        $revision = (int) $db->table('access.acc_roles')->where('id', $id)->value('role_revision');
        $payload = ['company_id' => $company, 'role_id' => $id, 'role_revision' => $revision, 'access_epoch' => $epoch];
        $result = $op === 'archive' ? WireResult::applied((object) ['status' => 204])
            : WireResult::applied((object) ['status' => $op === 'clone' ? 201 : 200, 'body' => $payload]);
        return [$result, $payload, match ($op) {
            'clone' => 'access.role.created', 'archive' => 'access.role.archived', default => 'access.role.updated',
        }];
    }

    private function replaceMatrix(ConnectionInterface $db, string $role, string $company, array $matrix): void
    {
        foreach (array_chunk($matrix, 100, preserve_keys: true) as $chunk) {
            $rows = [];
            foreach ($chunk as $permission => $grant) {
                $parts = explode('.', $permission);
                $module = array_shift($parts);
                $action = array_pop($parts);
                $rows[] = [
                    'role_id' => $role, 'company_id' => $company, 'permission_key' => $permission,
                    'module_key' => $grant['module_key'] ?? $module, 'entity_key' => $grant['entity_key'] ?? implode('.', $parts),
                    'action' => $grant['action'] ?? $action, 'data_scope' => $grant['data_scope'], 'effect' => $grant['effect'],
                    'stage_scope_json' => json_encode((object) $grant['stage_scope'], JSON_THROW_ON_ERROR),
                    'condition_json' => json_encode((object) $grant['condition'], JSON_THROW_ON_ERROR),
                    'field_policy_json' => json_encode((object) $grant['field_policy'], JSON_THROW_ON_ERROR),
                ];
            }
            $db->table('access.acc_role_permissions')->insert($rows);
        }
    }

    private function publish(ConnectionInterface $db, PreparedAuthorization $auth, WireCall $call, array $payload, string $type): void
    {
        $key = isset($payload['user_id']) ? 'access:user:'.$payload['user_id'] : 'access:role:'.$payload['role_id'];
        $sequence = $payload['role_revision'] ?? null;
        if ($sequence === null) {
            $sequence = (int) $db->scalar("SELECT pg_catalog.nextval('access.azg_audit_log_id_seq')", [], false);
        }
        $event = $this->outbox->buildEnvelope($call->operationId, $type, 'crm-core', 'intra_account', $auth->accountId,
            $auth->companyId, 'company', $auth->companyId, 'human', $auth->actorId, $auth->activeRoleId, $key,
            $sequence, $payload['role_revision'] ?? $payload['access_epoch'], $call->traceparent ?: ActiveRoleSwitchService::newTraceparent(), $payload);
        $stored = $this->outbox->write($db, $event, isset($payload['user_id']) ? ActiveRoleSwitchService::CONSUMERS : []);
        if ($stored->eventId !== $event->eventId) {
            throw new \LogicException('The role change was not published.');
        }
    }

    private function roleQuery(ConnectionInterface $db, string $company): Builder
    {
        return $db->table('access.acc_roles')->where('azguard_panel', 'crm')
            ->where(static fn (Builder $q) => $q->where('company_id', $company)->orWhereNull('company_id'));
    }

    private function role(ConnectionInterface $db, string $company, string $id, bool $lock, bool $write = false, bool $archived = false): object
    {
        $query = $this->roleQuery($db, $company)->where('id', $id);
        if (!$archived) {
            $query->whereNull('deleted_at')->where('is_archived', false);
        }
        $role = $query->first() ?? throw new WireError('resource_not_found', 404, 'The role is unavailable.');

        return $lock && !$role->is_system
            ? ($query->lock($write ? 'FOR UPDATE NOWAIT' : 'FOR SHARE NOWAIT')->first()
                ?? throw new WireError('authorization_changed', 409, 'The role changed.', true))
            : $role;
    }

    public function matrix(ConnectionInterface $db, string $role): array
    {
        $grants = [];
        foreach ($db->table('access.acc_role_permissions')->where('role_id', $role)->orderBy('permission_key')->get() as $row) {
            $grants[$row->permission_key] = ['permission_key' => $row->permission_key, 'effect' => $row->effect,
                'module_key' => $row->module_key, 'entity_key' => $row->entity_key, 'action' => $row->action, 'data_scope' => $row->data_scope];
            foreach (['stage_scope', 'condition', 'field_policy'] as $column) {
                $grants[$row->permission_key][$column] = json_decode($row->{$column.'_json'} ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $grants;
    }

    private static function deny(string $code): never
    {
        throw new WireError($code, 403, 'The requested role or assignment exceeds the delegated authority.');
    }
}
