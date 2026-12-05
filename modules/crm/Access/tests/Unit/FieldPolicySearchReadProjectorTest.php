<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Access\Application\Ports\EpochFenceRevalidator;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Domain\Fls\LeakproofSearchColumnMapper;
use FlexCrm\Modules\Access\Infrastructure\Fls\AntiOracleQueryAstGuard;
use FlexCrm\Modules\Access\Infrastructure\Fls\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Infrastructure\Fls\FieldPolicySearchReadProjector;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use PHPUnit\Framework\TestCase;

final class FieldPolicySearchReadProjectorTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0001-7000-8000-000000000001';
    private const string COMPANY_ID = '0194f3a0-0002-7000-8000-000000000002';
    private const string OTHER_COMPANY_ID = '0194f3a0-0002-7000-8000-000000000099';
    private const string ACTOR_ID = '0194f3a0-0003-7000-8000-000000000003';
    private const string ROLE_ID = '0194f3a0-0004-7000-8000-000000000004';

    public function test_holding_all_company_check_rejects_ids_outside_the_visibility_list(): void
    {
        $projector = $this->projector('holding_all', [self::COMPANY_ID]);
        $actor = $this->actor('holding_all');
        self::assertTrue($projector->allowsQueryField('display_name', ['company' => 'name']));
        $projector->beginRead($actor);

        self::assertNull($projector->projectRead($actor, [
            'id' => self::OTHER_COMPANY_ID,
            'type' => 'company',
            'name' => 'Outside',
        ], 'name'));

        $inside = $projector->projectRead($actor, [
            'id' => self::COMPANY_ID,
            'type' => 'company',
            'name' => 'Home',
        ], 'name');
        self::assertSame(self::COMPANY_ID, $inside['id'] ?? null);
        self::assertSame('Home', $inside['display_name'] ?? null);
    }

    public function test_scoped_mode_still_requires_department_membership_in_the_visibility_list(): void
    {
        $exists = false;
        $projector = $this->projector('company', [self::COMPANY_ID], 'scoped', $exists);
        $actor = $this->actor('scoped');
        self::assertTrue($projector->allowsQueryField('display_name', ['department' => 'name']));
        $projector->beginRead($actor);

        self::assertNull($projector->projectRead($actor, [
            'id' => '0194f3a0-0005-7000-8000-000000000005',
            'type' => 'department',
            'name' => 'Foreign',
        ], 'name'));
        self::assertTrue($exists);
    }

    public function test_empty_visibility_list_denies_without_treating_scoped_mode_as_allow(): void
    {
        $projector = $this->projector('company', [], 'scoped');
        $actor = $this->actor('scoped');
        self::assertTrue($projector->allowsQueryField('display_name', ['company' => 'name']));
        $projector->beginRead($actor);

        self::assertNull($projector->projectRead($actor, [
            'id' => self::COMPANY_ID,
            'type' => 'company',
            'name' => 'Home',
        ], 'name'));
    }

    /** @param list<string> $companyScopeIds */
    private function projector(string $dataScope, array $companyScopeIds, string $companyMode = 'holding_all', ?bool &$queried = null): FieldPolicySearchReadProjector
    {
        $builder = $this->createMock(Builder::class);
        $builder->method('useWritePdo')->willReturnSelf();
        $builder->method('where')->willReturnSelf();
        $builder->method('whereRaw')->willReturnSelf();
        $builder->method('whereNull')->willReturnSelf();
        $builder->method('exists')->willReturnCallback(static function () use (&$queried): bool {
            $queried = true;

            return false;
        });
        $connection = $this->createMock(Connection::class);
        $connection->method('table')->willReturn($builder);
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::ACCOUNT_ID,
            incarnation: 'inc-1',
            scopeId: self::COMPANY_ID,
            scopeMode: $companyMode === 'scoped' ? ScopeMode::Scoped : ScopeMode::HoldingAll,
            visibleScopeIds: [self::COMPANY_ID],
            actorId: self::ACTOR_ID,
            activeRoleId: self::ROLE_ID,
            searchPath: SchemaSearchPath::from('org,ext'),
            activeRoleSlug: 'employee',
        );
        $database = $this->createMock(ScopedDatabasePort::class);
        $database->method('scope')->willReturn($scope);
        $database->method('connection')->willReturn($connection);
        $authorization = new PreparedAuthorization(
            $connection,
            self::ACCOUNT_ID,
            self::COMPANY_ID,
            self::ACTOR_ID,
            'user',
            self::ACTOR_ID,
            self::ROLE_ID,
            'employee',
            '0194f3a0-0006-7000-8000-000000000006',
            '0194f3a0-0007-7000-8000-000000000007',
            1,
            1,
            1,
            1,
            1,
            1,
            'org.company.view',
            ResolvedFieldPolicy::fromRules([
                'id' => ['mode' => FieldPolicyMode::ReadOnly],
                'name' => ['mode' => FieldPolicyMode::ReadWrite],
            ]),
            dataScope: $dataScope,
            companyScopeIds: $companyScopeIds,
        );
        $pipeline = $this->createMock(AccessPipeline::class);
        $pipeline->method('prepare')->willReturn($authorization);
        $queries = new AntiOracleQueryAstGuard();

        return new FieldPolicySearchReadProjector(
            $pipeline,
            new FieldPolicyEnforcer($queries),
            new LeakproofSearchColumnMapper($queries),
            $this->createMock(EpochFenceRevalidator::class),
            $database,
        );
    }

    private function actor(string $companyMode): OrgActorContext
    {
        return new OrgActorContext(self::ACCOUNT_ID, self::COMPANY_ID, $companyMode, self::ACTOR_ID, self::ROLE_ID);
    }
}
