<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Provisioning;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Provisioning\Infrastructure\PostgresProvisioningCatalog;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantInitialSeeder;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/ProvisionSagaIdempotencyTest.php';

final class ProvisionSagaDropCompensationTest extends TestCase
{
    public function test_domain_guards_activation_and_third_failure(): void
    {
        $id = UuidV7::generate();
        foreach (range(1, 3) as $attempt) {
            $saga = new ProvisioningSaga($id, $id, SagaState::PostCloneHardened, $attempt, $id, []);
            self::assertSame($attempt < 3 ? SagaState::RetryCleanup : SagaState::Compensating, $saga->cleanupState());
            self::assertFalse($saga->state->allows(SagaState::Activated));
            self::assertTrue($saga->state->allows($saga->cleanupState()));
        }
        self::assertSame(12, count(SagaState::cases()));
        self::assertFalse(SagaState::Compensating->allows(SagaState::Activated));
        self::assertTrue(SagaState::FailedCompensated->terminal());
        $this->expectException(DomainProblem::class);
        ProvisioningSaga::assertUnactivated((object) ['activated_at' => '2026-11-29T18:00:00Z', 'status' => 'provisioning']);
    }

    #[Group('provisioning_pg')]
    public function test_three_seed_failures_drop_each_database_and_release_capacity_once(): void
    {
        $fixture = ProvisioningPgFixture::open();
        try {
            $seeder = new class extends TenantInitialSeeder {
                public array $incarnations = [];

                public function seed(PDO $db, object $resource, ProvisionAccountCommand $command, array $owner, array $snapshot, array $extraRoleCodes = []): string
                {
                    $this->incarnations[] = $resource->incarnation;
                    throw new RuntimeException('Injected tenant seed failure.');
                }
            };
            $fixture->app->instance(TenantInitialSeeder::class, $seeder);
            $id = $fixture->admit(ProvisioningTestInput::payload())['saga_id'];
            $fixture->awaitInitialLease($id);
            $saga = $fixture->db->table(PostgresProvisioningCatalog::SAGAS)->where('id', $id);
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                self::assertSame(1, $fixture->watchdog()->tick(id: $id));
                $row = $saga->first();
                self::assertSame($attempt < 3 ? SagaState::DbCloning->value : SagaState::FailedCompensated->value, $row->state);
                self::assertIsString($row->database_name);
                self::assertNotSame('', $row->database_name);
                self::assertSame(0, $fixture->physicalCount($row->database_name));
                if ($attempt < 3) {
                    self::assertSame($attempt + 1, $row->attempt_count);
                    self::assertNotNull($row->next_retry_at);
                    $saga->update(['next_retry_at' => $fixture->db->raw("pg_catalog.now() - interval '1 second'")]);
                }
            }
            self::assertCount(3, array_unique($seeder->incarnations));
            $status = $fixture->status($id);
            self::assertSame('FAILED_COMPENSATED', $status['state']);
            self::assertSame(3, $status['attempt_count']);
            self::assertSame('tenant_seed_failed', $status['last_error_code']);
            self::assertTrue($status['capacity_released']);
            self::assertSame('failed', $fixture->db->table(PostgresProvisioningCatalog::ACCOUNTS)->where('id', $row->account_id)->value('status'));
            self::assertSame(0, $fixture->db->table('provisioning.tenant_pg_clusters')->where('id', $fixture->cluster)->value('database_count'));
            self::assertSame(3, $fixture->db->table('provisioning.tenant_pg_lifecycle_operations')
                ->where('resource_ref', 'account:'.$row->account_id)
                ->where('status', 'succeeded')->where('observed_effect', 'dropped')->count());
            self::assertSame(0, $fixture->watchdog()->tick(id: $id));
        } finally {
            $fixture->close();
        }
    }

    #[Group('provisioning_pg')]
    public function test_drop_unactivated_refuses_an_activated_database(): void
    {
        $fixture = ProvisioningPgFixture::open();
        try {
            $id = $fixture->admit(ProvisioningTestInput::payload())['saga_id'];
            $fixture->awaitInitialLease($id);
            self::assertSame(1, $fixture->watchdog()->tick(id: $id));
            $receipt = $fixture->status($id);
            self::assertSame('COMPLETED', $receipt['state']);
            $account = $fixture->db->table(PostgresProvisioningCatalog::ACCOUNTS)->where('id', $receipt['account_id'])->first();
            $resource = $fixture->db->table(PostgresProvisioningCatalog::RESOURCES)->where('resource_ref', $account->tenant_resource_ref)->first();
            $cloner = $fixture->app->make(TenantDatabaseCloner::class);
            $management = $cloner->management($fixture->cluster);
            try {
                $cloner->dropUnactivated(
                    $management, $account, $resource, null, [],
                    static fn () => self::fail('The activated guard must run before the drop callback.'),
                );
                self::fail('An activated account was accepted for compensation.');
            } catch (DomainProblem $problem) {
                self::assertSame('provisioning.activated_database_drop_forbidden', $problem->errorCode);
                self::assertSame(1, $fixture->physicalCount($receipt['db_name']));
            }
        } finally {
            $fixture->close();
        }
    }
}
