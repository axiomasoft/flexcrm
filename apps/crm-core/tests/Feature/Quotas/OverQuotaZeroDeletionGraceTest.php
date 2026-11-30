<?php

declare(strict_types=1);

namespace FlexCrm\CrmCore\Tests\Feature\Quotas;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\OrgStructure\Application\Quotas\OverQuotaFreezeApplicator;
use FlexCrm\Modules\OrgStructure\Application\Quotas\SeatReconciliationService;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgOrgTransactionManager;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

#[Group('pg-integration')]
final class OverQuotaZeroDeletionGraceTest extends OrgHttpPostgresTestCase
{
    public function test_expiry_freezes_excess_rows_in_priority_order_and_members_can_exchange_active_seats(): void
    {
        [$branch, $recent, $older, $oldest] = $this->seedOverage();
        [$freeze, $reconcile] = $this->workerServices($branch);
        $expiry = new DateTimeImmutable('2026-11-15T00:00:00Z');
        $module = 'axiomasoft/vertical-construction';
        $apply = fn (DateTimeImmutable $at): array => $freeze->apply(
            self::ACCOUNT, 1, $expiry, $at, '1', '5', [$this->member, $this->foreignUser], [$module],
        );
        self::assertSame(['companies' => 0, 'seats' => 0, 'modules' => 0], $apply($expiry->modify('-1 second')));
        self::assertSame(10, $this->admin->table('org.org_users')->where('seat_state', 'active')->count());
        self::assertSame(['companies' => 2, 'seats' => 5, 'modules' => 1], $apply($expiry));
        self::assertSame(['companies' => 0, 'seats' => 0, 'modules' => 0], $apply($expiry));
        self::assertSame(10, $this->admin->table('org.org_users')->count());
        self::assertSame(3, $this->admin->table('org.org_companies')->count());
        self::assertEqualsCanonicalizing(
            [self::ACTOR, $this->member, $this->foreignUser, $recent, $older],
            $this->admin->table('org.org_users')->where('seat_state', 'active')->pluck('id')->all(),
        );
        foreach ([$this->foreignCompany, $branch] as $id) {
            self::assertSame('read_only_over_quota', $this->admin->table('org.org_companies')->where('id', $id)->value('quota_freeze_status'));
        }
        self::assertSame('active', $this->admin->table('org.org_companies')->where('id', self::COMPANY)->value('quota_freeze_status'));
        $registered = $this->admin->table('org.mod_modules')->where('name', $module)->first();
        self::assertSame('disabled', $registered->state);
        self::assertSame(['archive_read' => true, 'lifecycle_phase' => 'disabled_readonly'],
            json_decode($registered->meta, true, flags: JSON_THROW_ON_ERROR));

        $reconcile->exchange(self::ACCOUNT, $older, $oldest);
        $reconcile->exchange(self::ACCOUNT, $older, $oldest);
        self::assertSame('frozen_over_quota', $this->admin->table('org.org_users')->where('id', $older)->value('seat_state'));
        self::assertSame('active', $this->admin->table('org.org_users')->where('id', $oldest)->value('seat_state'));
        self::assertSame(5, $this->admin->table('org.org_users')->where('seat_state', 'active')->count());

        try {
            $this->admin->table('org.org_users')->where('id', self::ACTOR)->update(['seat_state' => 'frozen_over_quota']);
            self::fail('The database accepted an owner freeze.');
        } catch (QueryException $error) {
            self::assertSame('23514', $error->errorInfo[0]);
        }
    }

    /** @return array{string, string, string, string} */
    private function seedOverage(): array
    {
        $branch = UuidV7::generate();
        $ids = [];
        $this->admin->table('org.org_companies')->where('id', self::COMPANY)->update(['is_primary' => true]);
        $label = OrgIdentifier::companyLabel($branch);
        $this->admin->table('org.org_companies')->insert([
            'id' => $branch, 'label' => $label, 'name' => 'Third company', 'kind' => 'legal_entity',
            'path' => OrgIdentifier::companyLabel(self::COMPANY).'.'.$label, 'parent_company_id' => self::COMPANY,
        ]);
        for ($i = 0; $i < 7; $i++) {
            $ids[] = $id = UuidV7::generate();
            $this->admin->table('org.org_users')->insert([
                'id' => $id, 'full_name' => 'Quota member '.$i, 'email' => $id.'@example.test',
                'last_seen_at' => new DateTimeImmutable('2026-11-01T00:00:00Z')->modify('-'.$i.' days'),
            ]);
        }
        $this->admin->table('org.mod_modules')->insert([
            'name' => 'axiomasoft/vertical-construction', 'version' => '1', 'state' => 'enabled',
        ]);

        return [$branch, $ids[0], $ids[1], $ids[2]];
    }

    /** @return array{OverQuotaFreezeApplicator, SeatReconciliationService} */
    private function workerServices(string $branch): array
    {
        $this->admin->statement('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_worker');
        $this->app['config']->set('database.connections.quota_worker', array_replace(
            $this->admin->getConfig(),
            ['username' => 'crm_core_worker', 'password' => self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER')],
        ));
        $worker = $this->app['db']->connection('quota_worker');
        self::assertSame($this->database, $worker->scalar('SELECT pg_catalog.current_database()', [], false));
        self::assertSame('crm_core_worker', $worker->scalar('SELECT current_user', [], false));
        $scope = new ScopeContext(
            'flexcrm', self::ACCOUNT, self::INCARNATION, self::COMPANY, ScopeMode::HoldingAll, [self::COMPANY, $this->foreignCompany, $branch],
            self::ACTOR, self::ROLE, SchemaSearchPath::from(['org', 'ext', 'pg_temp']),
            extensionGucs: ['vaulter.tenant_id' => null], activeRoleSlug: 'company_owner', scopeGucNoun: 'company',
            binding: new TenantBindingExpectation(self::RESOURCE, self::INCARNATION, self::GENERATION),
        );
        $guard = new TenantSqlGuard();
        $connections = new PgConnectionResolver($worker, $guard);
        $transactions = new PgOrgTransactionManager($connections,
            static fn (callable $work): mixed => TenantSqlTransaction::run($worker, $scope,
                static fn (Connection $db): mixed => $guard->within($db, $scope, $work)), $guard);

        return [new OverQuotaFreezeApplicator($transactions, $connections), new SeatReconciliationService($transactions, $connections)];
    }
}
