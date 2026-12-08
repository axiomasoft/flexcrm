<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Context\AssignmentScopePhase;
use AzGuard\Context\AssignmentScopeRuntime;
use AzGuard\Contracts\Authorization\AfterHook;
use AzGuard\Contracts\Authorization\BeforeHook;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Contracts\Authorization\GrantCondition;
use AzGuard\Contracts\Authorization\Restriction;
use AzGuard\Contracts\Changes\ChangeParticipant;
use AzGuard\Contracts\Scopes\QueryableAssignmentScopeDefinition;
use AzGuard\Contracts\Scopes\QueryableAssignmentScopeEvaluator;
use AzGuard\Contracts\Scopes\ResourceScopeResolver;
use AzGuard\Contracts\Sources\FencesReads;
use AzGuard\Contracts\Sources\FiltersQueries;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Contracts\Subjects\AzGuardSubject;
use AzGuard\Contracts\Subjects\SubjectResolver;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\BeforeResult;
use AzGuard\Kernel\Decision\CodeStateToken;
use AzGuard\Kernel\Decision\Decision;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelSettings;
use AzGuard\Panels\Reads;
use AzGuard\Panels\StateRefresh;
use DateTimeImmutable;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionEntry;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AccessScopeQueryFilter;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\ActiveRoleGrantCondition;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\ActorSubjectResolver;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AntiEscalationChangeParticipant;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AppSeatEntitlementRestriction;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\CompiledPermissionCatalogSource;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\DatabaseDynamicRoleSource;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\EntityResourceScopeResolver;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\EpochFenceReadGuard;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\ExplainTraceAfterHook;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmActorSubject;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmGucTransactionInitializer;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FourEpochCacheKeySaltProvider;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OrgLtreeAssignmentScopeEvaluator;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OverQuotaReadOnlyRestriction;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\StageScopeGrantCondition;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TariffEntitlementRestriction;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantRoleAndGrantSource;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\Tx0GuardBeforeHook;
use FlexCrm\Sdk\Entity\EntityRef;
use Illuminate\Database\Connection as IlluminateConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use PHPUnit\Framework\TestCase;

final class AzGuardSpiBindingContractTest extends TestCase
{
    public function test_all_eight_primary_and_six_companion_azguard_spis_match_live_vendor_contracts(): void
    {
        $contracts = [
            CompiledPermissionCatalogSource::class => [ProvidesPermissions::class],
            DatabaseDynamicRoleSource::class => [ProvidesGrants::class, ProvidesRoleGrants::class, ProvidesPermissions::class, FiltersQueries::class],
            TenantRoleAndGrantSource::class => [ProvidesGrants::class, ProvidesRoleGrants::class, FiltersQueries::class],
            OrgLtreeAssignmentScopeEvaluator::class => [QueryableAssignmentScopeEvaluator::class],
            EntityResourceScopeResolver::class => [ResourceScopeResolver::class],
            ActiveRoleGrantCondition::class => [GrantCondition::class, FiltersAccessQueries::class],
            StageScopeGrantCondition::class => [GrantCondition::class, FiltersAccessQueries::class],
            TariffEntitlementRestriction::class => [Restriction::class, FiltersAccessQueries::class],
            AppSeatEntitlementRestriction::class => [Restriction::class, FiltersAccessQueries::class],
            OverQuotaReadOnlyRestriction::class => [Restriction::class, FiltersAccessQueries::class],
            FourEpochCacheKeySaltProvider::class => [],
            FlexCrmGucTransactionInitializer::class => [],
            EpochFenceReadGuard::class => [FencesReads::class],
            AccessScopeQueryFilter::class => [FiltersAccessQueries::class],
            Tx0GuardBeforeHook::class => [BeforeHook::class, FiltersAccessQueries::class],
            ExplainTraceAfterHook::class => [AfterHook::class],
            AntiEscalationChangeParticipant::class => [ChangeParticipant::class],
            FlexCrmActorSubject::class => [AzGuardSubject::class],
            ActorSubjectResolver::class => [SubjectResolver::class],
        ];

        foreach ($contracts as $class => $interfaces) {
            self::assertTrue(class_exists($class), 'Missing SPI class '.$class);
            foreach ($interfaces as $interface) {
                self::assertTrue(
                    is_subclass_of($class, $interface),
                    sprintf('%s must implement %s', $class, $interface),
                );
            }
        }
    }

    public function test_all_tariff_app_seat_and_over_quota_restrictions_never_exempt_super_admin(): void
    {
        $tariff = new TariffEntitlementRestriction();
        $appSeat = new AppSeatEntitlementRestriction();
        $overQuota = new OverQuotaReadOnlyRestriction();

        self::assertFalse($tariff->exemptsSuperAdmin());
        self::assertFalse($appSeat->exemptsSuperAdmin());
        self::assertFalse($overQuota->exemptsSuperAdmin());

        $catalog = new CompiledPermissionCatalog(
            catalogSha256: str_repeat('a', 64),
            epochTag: 'v1',
            permissions: [
                'construction.site.manage' => new CompiledPermissionEntry(
                    key: 'construction.site.manage',
                    domain: 'construction',
                    title: 'Manage Sites',
                    description: 'Manage construction sites',
                    supportedScopes: ['company', 'resource'],
                    tariffSlot: 'app:construction',
                    requiresAppSeat: true,
                ),
            ],
            presets: [],
            legacyAliasMap: [],
        );

        $deniedSeatRestriction = new AppSeatEntitlementRestriction(
            catalog: $catalog,
            seatChecker: static fn (): bool => false,
        );
        $panel = $this->makePanel();
        $tenant = TenantRef::of('account', '0194f3a0-0001-7000-8000-000000000010');
        $request = AccessRequest::for(
            SubjectRef::of('user', '0194f3a0-0001-7000-8000-000000000020'),
            PermissionKey::of('crm', 'construction.site.manage'),
        )->inTenant($tenant);
        $ctx = $this->makeEvaluationContext($panel, AccessScope::in($tenant));

        $gate = $this->createMock(TariffGatePort::class);
        $gate->expects(self::once())->method('hasFeature')->with($tenant->id(), 'app:construction', true)->willReturn(false);
        $tariff = new TariffEntitlementRestriction(tariffGate: $gate, catalog: $catalog);
        self::assertTrue($tariff->appliesTo($request, $ctx));
        self::assertSame('tariff_feature_disabled', $tariff->check($request, $ctx)->reason());
        $unknown = AccessRequest::for($request->subject(), PermissionKey::of('crm', 'construction.unknown.view'))->inTenant($tenant);
        self::assertFalse($tariff->appliesTo($unknown, $ctx));

        self::assertTrue($deniedSeatRestriction->check($request, $ctx)->denied());
        self::assertSame('app_seat_required', $deniedSeatRestriction->check($request, $ctx)->reason());
        self::assertSame('deny', $deniedSeatRestriction->predicate($request, 'site', $ctx)->operation);
    }

    public function test_tx0_guard_before_hook_rejects_open_database_transaction_s04(): void
    {
        $panel = $this->makePanel();
        $tenant = TenantRef::of('account', '0194f3a0-0001-7000-8000-000000000010');
        $request = AccessRequest::for(
            SubjectRef::of('user', '0194f3a0-0001-7000-8000-000000000020'),
            PermissionKey::of('crm', 'sales.deal.view'),
        )->inTenant($tenant);
        $ctx = $this->makeEvaluationContext($panel, AccessScope::in($tenant));

        $cleanHook = new Tx0GuardBeforeHook(static fn (): int => 0);
        self::assertSame(BeforeResult::Continue, $cleanHook->before($request, $ctx));

        $inTxHook = new Tx0GuardBeforeHook(static fn (): int => 1);
        try {
            $inTxHook->before($request, $ctx);
            self::fail('Expected authority_in_open_transaction DomainProblem when transactionLevel() > 0.');
        } catch (DomainProblem $problem) {
            self::assertSame('access.authority_in_open_transaction', $problem->errorCode);
            self::assertSame('authority_in_open_transaction', $problem->legacyV1Code());
        }
    }

    public function test_s21_zero_vendor_migrations_and_valid_azguard_options_config(): void
    {
        $repoRoot = dirname(__DIR__, 5);
        $azguardConfig = require $repoRoot.'/apps/crm/config/azguard.php';
        $packmanConfig = require $repoRoot.'/apps/crm/config/packman.php';
        $packmanSchemaConfig = require $repoRoot.'/apps/crm/config/packman-schema.php';

        self::assertFalse($packmanConfig['schema']['auto_load_migrations']);
        self::assertFalse($packmanSchemaConfig['auto_load_migrations']);
        self::assertFalse($azguardConfig['sources']['dynamic_roles']['auto_load_migrations']);

        // Verify AzGuardOptions closed schema accepts config/azguard.php cleanly.
        $options = AzGuardOptions::fromArray($azguardConfig);
        self::assertFalse($options->scheduleEnabled());
        self::assertSame('uuid', $options->hostKeys());
        self::assertSame(FourEpochCacheKeySaltProvider::class, $azguardConfig['sources']['dynamic_roles']['four_epoch_salt_provider']);

        $source = new DatabaseDynamicRoleSource(new \Illuminate\Container\Container());
        self::assertSame(Volatility::Volatile, $source->volatility());

        $condition = new ActiveRoleGrantCondition();
        $tenant = TenantRef::of('account', '0194f3a0-0001-7000-8000-000000000010');
        $scope = AccessScope::in($tenant);
        $request = AccessRequest::for(
            SubjectRef::of('user', '0194f3a0-0001-7000-8000-000000000020'),
            PermissionKey::of('crm', 'sales.deal.view'),
        )->inScope($scope);
        $ctx = $this->makeEvaluationContext($this->makePanel(), $scope);

        $shareGrant = Grant::of(PermissionPattern::of('crm', 'sales.deal.view'), 'dynamic_roles', $scope, fields: [
            'grant_origin' => 'entity_share',
            'share_id' => '0194f3a0-0001-7000-8000-000000000030',
            'company_id' => '0194f3a0-0001-7000-8000-000000000040',
            'resource_ref' => 'sales.deal:0194f3a0-0001-7000-8000-000000000050',
        ]);
        $predicate = $condition->predicate($request, 'deal', $ctx, $shareGrant);
        self::assertSame('all', $predicate->operation);

        $missingRefGrant = Grant::of(PermissionPattern::of('crm', 'sales.deal.view'), 'dynamic_roles', $scope, fields: [
            'grant_origin' => 'entity_share',
            'share_id' => '0194f3a0-0001-7000-8000-000000000030',
            'company_id' => '0194f3a0-0001-7000-8000-000000000040',
        ]);
        self::assertSame('deny', $condition->predicate($request, 'deal', $ctx, $missingRefGrant)->operation);
    }

    public function test_org_ltree_evaluator_switches_adaptively_at_128_nodes_and_returns_true(): void
    {
        $evaluator = new OrgLtreeAssignmentScopeEvaluator();
        $panel = $this->makePanel();
        $tenant = TenantRef::of('account', '0194f3a0-0001-7000-8000-000000000010');
        $scope = AccessScope::in($tenant);
        $subject = SubjectRef::of('user', '0194f3a0-0001-7000-8000-000000000020');

        $definition = $this->createMock(QueryableAssignmentScopeDefinition::class);

        $smallIds = array_map(
            static fn (int $i): string => sprintf('0194f3a0-0004-7000-8000-%012x', $i),
            range(1, 16),
        );
        $smallRuntime = new AssignmentScopeRuntime(
            panel: $panel,
            scope: $scope,
            subject: $subject,
            user: null,
            role: null,
            grant: Grant::of(PermissionPattern::of('crm', 'sales.deal.view'), 'flexcrm.dynamic_roles', $scope, fields: [
                'scope_kind' => 'department_subtree',
                'department_ids' => $smallIds,
                'scope_ltree' => 'root.sales',
            ]),
            actor: null,
            actorModel: null,
            now: new DateTimeImmutable(),
            phase: AssignmentScopePhase::Access,
        );

        $smallBuilder = $this->makeEloquentBuilder();
        self::assertTrue($evaluator->eligibleContexts($smallRuntime, $definition, $smallBuilder));
        self::assertStringContainsString('department_id = ANY(?::uuid[])', $smallBuilder->toSql());

        $largeIds = array_map(
            static fn (int $i): string => sprintf('0194f3a0-0004-7000-8000-%012x', $i),
            range(1, 129),
        );
        $largeRuntime = new AssignmentScopeRuntime(
            panel: $panel,
            scope: $scope,
            subject: $subject,
            user: null,
            role: null,
            grant: Grant::of(PermissionPattern::of('crm', 'sales.deal.view'), 'flexcrm.dynamic_roles', $scope, fields: [
                'scope_kind' => 'department_subtree',
                'department_ids' => $largeIds,
                'scope_ltree' => 'root.sales',
            ]),
            actor: null,
            actorModel: null,
            now: new DateTimeImmutable(),
            phase: AssignmentScopePhase::Access,
        );

        $largeBuilder = $this->makeEloquentBuilder();
        self::assertTrue($evaluator->eligibleContexts($largeRuntime, $definition, $largeBuilder));
        self::assertStringContainsString('dept_path <@ ?::ext.ltree', $largeBuilder->toSql());
    }

    public function test_entity_resource_resolver_actor_subject_resolver_fence_guard_and_explain_hook(): void
    {
        $tenant = TenantRef::of('account', '0194f3a0-0001-7000-8000-000000000010');
        $resolver = new EntityResourceScopeResolver();
        $ref = EntityRef::of('construction.site', '0194f3a0-0009-7000-8000-000000000099');
        $resolvedScope = $resolver->resolve($ref, AccessScope::in($tenant));

        self::assertSame('construction.site', $resolvedScope->context->type());
        self::assertSame('0194f3a0-0009-7000-8000-000000000099', $resolvedScope->context->id());

        // External collaborator vs internal employee separation
        $subjectResolver = new ActorSubjectResolver();
        $internal = FlexCrmActorSubject::forInternalEmployee('0194f3a0-0001-7000-8000-000000000021');
        $external = FlexCrmActorSubject::forExternalCollaborator('0194f3a0-0001-7000-8000-000000000022');
        self::assertSame('user', $subjectResolver->resolve($internal)->type());
        self::assertSame('external_user', $subjectResolver->resolve($external)->type());
        self::assertTrue($external->requiresStandaloneAppSeat());
        self::assertFalse($internal->requiresStandaloneAppSeat());

        // EpochFenceReadGuard retries 3 times on drift then fails with access.consistency_error
        $counter = 0;
        $epochsRepo = $this->createMock(EpochFenceRepository::class);
        $epochsRepo->method('readVector')->willReturnCallback(static function () use (&$counter): array {
            ++$counter;

            return [
                'rev_epoch' => 1,
                'policy_epoch' => $counter,
                'role_epoch' => 1,
                'app_seat_epoch' => 1,
                'catalog_hash' => '0123456789abcdef',
            ];
        });
        $fenceGuard = new EpochFenceReadGuard($epochsRepo, static fn (): string => '0194f3a0-0001-7000-8000-000000000021');
        try {
            $fenceGuard->readFenced($this->makePanel(), $tenant, static fn (): string => 'data');
            self::fail('Expected consistency_error after 3 retries.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('access.consistency_error', $problem->errorCode);
        }

        // ExplainTraceAfterHook records 7-stage trace
        $hook = new ExplainTraceAfterHook();
        $panel = $this->makePanel();
        $scope = AccessScope::in($tenant);
        $request = AccessRequest::for($subjectResolver->resolve($internal), PermissionKey::of('crm', 'sales.deal.view'))->inScope($scope);
        $decision = Decision::allow(DecisionReason::Granted, CodeStateToken::of('crm', 'b1', hash('sha256', 'p')), $scope);
        $hook->after($request, $this->makeEvaluationContext($panel, $scope), $decision);

        $trace = $hook->lastTrace();
        self::assertNotNull($trace);
        self::assertCount(7, $trace['stages']);
        self::assertTrue($trace['stages']['s7_decision']['allowed']);
    }

    private function makePanel(): Panel
    {
        return new Panel(
            id: 'crm',
            label: 'CRM',
            default: true,
            settings: new PanelSettings(null, null, 300, 1, Reads::Primary, StateRefresh::Request, false, []),
            subjectModels: [],
            pluginIds: [],
        );
    }

    private function makeEvaluationContext(Panel $panel, AccessScope $scope): EvaluationContext
    {
        $ctx = $this->createMock(EvaluationContext::class);
        $ctx->method('panel')->willReturn($panel);
        $ctx->method('scope')->willReturn($scope);
        $ctx->method('scopes')->willReturn([$scope->context]);
        $ctx->method('now')->willReturn(new DateTimeImmutable());
        $ctx->method('actor')->willReturn(ActorRef::of('user', '0194f3a0-0001-7000-8000-000000000020'));

        return $ctx;
    }

    /**
     * @return Builder<Model>
     */
    private function makeEloquentBuilder(): Builder
    {
        $conn = $this->createMock(IlluminateConnection::class);
        $resolver = new \Illuminate\Database\ConnectionResolver(['pgsql' => $conn]);
        $resolver->setDefaultConnection('pgsql');
        Model::setConnectionResolver($resolver);
        $grammar = new PostgresGrammar($conn);
        $conn->method('query')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($conn, $grammar, new PostgresProcessor()));
        $query = $conn->query();
        $query->from('org.departments');
        $builder = new Builder($query);
        $builder->setModel(new class extends Model {
            protected $table = 'org.departments';
        });

        return $builder;
    }
}
