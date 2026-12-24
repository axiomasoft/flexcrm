<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelSettings;
use AzGuard\Panels\Reads;
use AzGuard\Panels\StateRefresh;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\Access\Application\Services\ResourceGrantMatcher;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AccessScopeQueryFilter;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\EpochFenceReadGuard;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OrgScopeResourceMatcher;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class WorkspaceScopeParityTest extends TestCase
{
    private const string PERMISSION = 'crm.deal.view';
    private const string ACTOR = '0194f3a0-0001-7000-8000-000000000021';
    private const string PARENT = '0194f3a0-0001-7000-8000-000000000022';
    private const string CHILD = '0194f3a0-0001-7000-8000-000000000023';
    private const string ACCOUNT = '0194f3a0-0001-7000-8000-000000000024';

    public function testWholeCompanyAndVisibleCompanyChecksCannotPromoteRestrictedGrants(): void
    {
        $scope = new ScopeContext('flexcrm', self::ACCOUNT, 'inc', self::CHILD, ScopeMode::Scoped, [self::CHILD],
            self::ACTOR, 'role', SchemaSearchPath::from(['access', 'pg_temp']), activeRoleSlug: 'employee',
            scopeGucNoun: 'company', binding: new TenantBindingExpectation('tenant:fixture', 'inc', '1'));
        $prepare = static fn (array $companies, string $data = 'company', array $condition = [], array $stage = [], string $actor = self::ACTOR) =>
            new PreparedAuthorization(new \stdClass(), self::ACCOUNT, self::CHILD, $actor, 'user', $actor, 'role', 'employee',
                'session', 'assignment', 1, 1, 1, 1, 1, 1, self::PERMISSION, ResolvedFieldPolicy::fromRules([]),
                dataScope: $data, condition: $condition, stageScope: $stage, companyScopeIds: $companies);

        self::assertTrue($prepare([self::CHILD])->allowsWholeCompany());
        self::assertFalse($prepare([self::CHILD], 'own')->allowsWholeCompany());
        self::assertFalse($prepare([self::PARENT])->allowsWholeCompany());
        self::assertFalse($prepare([self::CHILD], condition: ['requires_ack' => true])->allowsWholeCompany());
        self::assertFalse($prepare([self::CHILD], stage: ['default' => []])->allowsWholeCompany());
        self::assertSame([self::CHILD], $prepare([self::PARENT, self::CHILD], 'holding_all')->visibleCompaniesFor($scope));
        self::assertSame([], $prepare([self::PARENT])->visibleCompaniesFor($scope));
        self::assertSame([], $prepare([self::CHILD], actor: self::PARENT)->visibleCompaniesFor($scope));
    }

    public function testPointAndBatchRejectMissingPipelineMalformedConditionAndInvisibleCompany(): void
    {
        $claims = new AccessEvaluationContext(self::ACCOUNT, '1', self::CHILD, ScopeMode::Scoped, self::ACTOR,
            '0194f3a0-0001-7000-8000-000000000025', 'employee', 1, 1, 1, 1);
        $grant = ['module_key' => 'crm', 'entity_key' => 'deal', 'action' => 'view', 'effect' => 'allow',
            'data_scope' => 'company', 'condition' => [], 'stage_scope' => [
                'default' => ['visible_stages' => ['open']], 'pipelines' => ['restricted' => []],
            ]];
        foreach ([
            ['sales', [], [self::CHILD], true],
            [null, [], [self::CHILD], false],
            ['restricted', [], [self::CHILD], false],
            ['sales', ['requires_ack' => 0], [self::CHILD], false],
            ['sales', [], [self::PARENT], false],
        ] as [$pipeline, $condition, $visible, $allowed]) {
            $resource = (object) ['company_id' => self::CHILD, 'pipeline_id' => $pipeline, 'stage' => 'open'];
            $grant['condition'] = $condition;
            self::assertSame($allowed, ResourceGrantMatcher::withinGrant($claims, $resource, $grant, false, [], $visible, []));
            self::assertSame($allowed, OrgScopeResourceMatcher::allows($claims->toClaims(),
                ['visible_companies' => $visible], $grant, self::PERMISSION, $resource));
        }
    }

    public function testFallbackAndPointCannotExpandAnEmptyBranchEvenForAnAuthorOrMember(): void
    {
        $claims = ['actor_id' => self::ACTOR, 'company_id' => self::CHILD];
        $child = (object) ['company_id' => self::CHILD, 'author_id' => self::ACTOR, 'group_member_ids' => [self::ACTOR]];
        $parent = (object) ['company_id' => self::PARENT];
        $visible = [self::CHILD, self::PARENT];
        $fields = ['scope_company_id' => self::CHILD, 'data_scope' => 'holding_subtree', 'visible_company_ids' => $visible];
        $request = AccessRequest::for(SubjectRef::of('user', self::ACTOR), PermissionKey::of('crm', self::PERMISSION));
        $context = $this->createStub(EvaluationContext::class);
        $predicate = static function (array $fields) use ($request, $context): AccessPredicate {
            $grant = Grant::of(PermissionPattern::of('crm', self::PERMISSION), 'dynamic_roles',
                AccessScope::in(TenantRef::of('account', self::ACCOUNT)), fields: $fields);

            return (new AccessScopeQueryFilter())->predicate($request, 'deal', $context, $grant);
        };
        $snapshot = ['visible_companies' => $visible, 'subtree_companies' => []];
        foreach ([[], ['include_member_of_group' => true], ['task_accept_author_or_perm' => true]] as $condition) {
            $grant = $fields + ['condition' => $condition];
            foreach ([[], ['subtree_company_ids' => []], ['subtree_company_ids' => [self::CHILD, null]]] as $branch) {
                self::assertEquals(AccessPredicate::deny(), $predicate($grant + $branch));
            }
            foreach ([$child, $parent, null] as $object) {
                self::assertFalse(OrgScopeResourceMatcher::allows($claims, $snapshot, $grant, self::PERMISSION, $object));
            }
        }

        $snapshot['subtree_companies'] = [self::CHILD];
        $fields['subtree_company_ids'] = [self::CHILD];
        self::assertNotEquals(AccessPredicate::deny(), $predicate($fields));
        self::assertTrue(OrgScopeResourceMatcher::allows($claims, $snapshot, $fields, self::PERMISSION, $child));
        self::assertFalse(OrgScopeResourceMatcher::allows($claims, $snapshot, $fields, self::PERMISSION, $parent));
        foreach ([['effect' => 'deny'], ['condition' => null], ['stage_scope' => null], ['condition' => ['unknown' => true]], ['condition' => ['requires_ack' => 1]]] as $extra) {
            self::assertEquals(AccessPredicate::deny(), $predicate($fields + $extra));
            self::assertFalse(OrgScopeResourceMatcher::allows($claims, $snapshot, $fields + $extra, self::PERMISSION, $child));
        }
        foreach ([['task_assignee_only' => true], ['requires_ack' => true], ['publisher_not_editor' => true]] as $condition) {
            self::assertFalse(OrgScopeResourceMatcher::allows($claims, $snapshot, $fields + ['condition' => $condition], self::PERMISSION, $child));
        }
        $grant = $fields + ['stage_scope' => ['default' => ['visible_stages' => ['open']], 'pipelines' => ['restricted' => []]]];
        $child->stage = 'open';
        self::assertFalse(OrgScopeResourceMatcher::allows($claims, $snapshot, $grant, self::PERMISSION, $child));
        $child->pipeline_id = 'restricted';
        self::assertFalse(OrgScopeResourceMatcher::allows($claims, $snapshot, $grant, self::PERMISSION, $child));
        $child->pipeline_id = 'ordinary';
        self::assertTrue(OrgScopeResourceMatcher::allows($claims, $snapshot, $grant, self::PERMISSION, $child));
    }

    public function testOnlyExplicitNoneCanGrantGroupMembershipAndNeverAnAuthorException(): void
    {
        $claims = new AccessEvaluationContext(self::ACCOUNT, '1', self::CHILD, ScopeMode::Scoped, self::ACTOR,
            '0194f3a0-0001-7000-8000-000000000025', 'employee', 1, 1, 1, 1);
        $subject = SubjectRef::of('user', self::ACTOR);
        $request = AccessRequest::for($subject, PermissionKey::of('crm', 'tsk.task.view'));
        $evaluation = $this->createStub(EvaluationContext::class);
        $assert = static function (array $scope, array $condition, bool $member, bool $allowed, string $company = self::CHILD,
            bool $task = true) use ($claims, $request, $evaluation): void {
            $permission = $task ? 'tsk.task.view' : self::PERMISSION;
            $resource = (object) [
                'company_id' => $company, 'author_id' => self::ACTOR, 'group_id' => 'team',
                'group_member_ids' => $member ? [self::ACTOR] : [],
            ];
            $grant = $scope + ['condition' => $condition, 'scope_company_id' => self::CHILD, 'stage_scope' => [],
                'module_key' => $task ? 'tsk' : 'crm', 'entity_key' => $task ? 'task' : 'deal', 'action' => 'view', 'effect' => 'allow'];
            self::assertSame($allowed, ResourceGrantMatcher::withinGrant($claims, $resource, $grant, false,
                [], [self::CHILD], $member ? ['team'] : []));
            self::assertSame($allowed, OrgScopeResourceMatcher::allows($claims->toClaims(), [], $grant, $permission, $resource));
            $contribution = Grant::of(PermissionPattern::of('crm', $permission), 'dynamic_roles',
                AccessScope::in(TenantRef::of('account', self::ACCOUNT)), fields: $grant);
            $query = (new AccessScopeQueryFilter())->predicate(
                $task ? $request : AccessRequest::for($request->subject(), PermissionKey::of('crm', $permission)),
                $grant['entity_key'], $evaluation, $contribution,
            );
            if (OrgScopeResourceMatcher::grantConditions($grant, $permission) === null) {
                self::assertEquals(AccessPredicate::deny(), $query);
            } elseif (($grant['data_scope'] ?? null) === 'none' && isset($condition['task_accept_author_or_perm'])) {
                unset($grant['condition']['task_accept_author_or_perm']);
                $groupGrant = Grant::of(PermissionPattern::of('crm', $permission), 'dynamic_roles',
                    AccessScope::in(TenantRef::of('account', self::ACCOUNT)), fields: $grant);
                self::assertEquals((new AccessScopeQueryFilter())->predicate($request, 'task', $evaluation, $groupGrant), $query);
            } elseif ($allowed) {
                self::assertNotEquals(AccessPredicate::deny(), $query);
            }
        };
        $author = ['task_accept_author_or_perm' => true];
        $group = ['include_member_of_group' => true];
        foreach ([[], ['data_scope' => null], ['data_scope' => []], ['data_scope' => 'unknown']] as $invalid) {
            foreach ([$author, $group, $author + $group] as $flags) {
                $assert($invalid, $flags, true, false);
            }
        }
        $none = ['data_scope' => 'none'];
        $assert($none, $author, false, false);
        $assert($none, $author + $group, false, false);
        $assert($none, $author + $group, true, true);
        $assert($none, $group, true, false, self::PARENT);
        $assert($none, $group + ['task_assignee_only' => true], true, false);
        $assert(['data_scope' => 'own'], $author, false, true);
        $assert(['data_scope' => 'own'], $author, false, false, task: false);
    }

    public function testMissingVectorNeverReadsAndChangingVectorDiscardsRowsAndCount(): void
    {
        $panel = new Panel('crm', 'CRM', true, new PanelSettings(null, null, 300, 1, Reads::Primary, StateRefresh::Request, false, []), [], []);
        $tenant = TenantRef::of('account', self::ACCOUNT);
        $vector = ['rev_epoch' => 1, 'role_epoch' => 1, 'app_seat_epoch' => 1, 'policy_epoch' => 1, 'catalog_hash' => '0123456789abcdef'];
        foreach ([null, [], ['role_epoch' => 0] + $vector, ['catalog_hash' => ''] + $vector] as $invalid) {
            $repository = $this->createStub(EpochFenceRepository::class);
            $repository->method('readVector')->willReturn($invalid);
            try {
                (new EpochFenceReadGuard($repository, static fn () => self::ACTOR))
                    ->readFenced($panel, $tenant, static fn () => self::fail('Unproven vector reached the reader.'));
                self::fail('An unavailable authorization state was accepted.');
            } catch (DomainProblem $error) {
                self::assertSame('access.consistency_error', $error->errorCode);
            }
        }

        $repository = $this->createStub(EpochFenceRepository::class);
        $new = ['role_epoch' => 2] + $vector;
        $repository->method('readVector')->willReturn($vector, $new, $new, $new);
        $reads = 0;
        $result = (new EpochFenceReadGuard($repository, static fn () => self::ACTOR))
            ->readFenced($panel, $tenant, static function () use (&$reads): array {
                return ++$reads === 1 ? ['rows' => ['withdrawn'], 'count' => 1] : ['rows' => [], 'count' => 0];
            });
        self::assertSame(2, $reads);
        self::assertSame(['rows' => [], 'count' => 0], $result);

        $repository = $this->createStub(EpochFenceRepository::class);
        $repository->method('readVector')->willReturn($vector);
        $who = self::ACTOR;
        $guard = new EpochFenceReadGuard($repository, static function () use (&$who): string {
            return $who;
        });
        $attempts = 0;
        try {
            $guard->readFenced($panel, $tenant, static function () use (&$who, &$attempts): string {
                ++$attempts;
                $who = '0194f3a0-0001-7000-8000-000000000026';

                return 'withdrawn';
            });
            self::fail('A new identity retried the previous reader.');
        } catch (DomainProblem $problem) {
            self::assertSame('access.consistency_error', $problem->errorCode);
            self::assertSame(1, $attempts);
        }
    }
}
