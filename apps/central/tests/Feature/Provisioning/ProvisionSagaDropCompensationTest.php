<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Provisioning;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Provisioning\Application\SagaStepExecutor;
use FlexCrm\Modules\Provisioning\Infrastructure\PostgresProvisioningCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresDropJournalRepository;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantInitialSeeder;
use Illuminate\Database\QueryException;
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
                $row = (clone $saga)->sole();
                self::assertSame($attempt < 3 ? SagaState::DbCloning->value : SagaState::FailedCompensated->value, $row->state);
                self::assertIsString($row->database_name);
                self::assertNotSame('', $row->database_name);
                self::assertSame(0, $fixture->physicalCount($row->database_name));
                if ($attempt < 3) {
                    self::assertSame($attempt + 1, $row->attempt_count);
                    self::assertNotNull($row->next_retry_at);
                    $saga->update(['next_retry_at' => $fixture->db->raw("pg_catalog.now() - interval '1 second'")]);
                    $fixture->awaitInitialLease($id);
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
            $receipts = $fixture->db->table('provisioning.tenant_pg_lifecycle_outbox as receipt')
                ->join('provisioning.tenant_pg_lifecycle_operations as op', 'op.id', '=', 'receipt.operation_id')
                ->whereColumn('receipt.incarnation', 'op.incarnation')->whereColumn('receipt.resource_ref', 'op.resource_ref')
                ->where('receipt.effect', 'dropped')->where('receipt.receipt_version', 2)->where('op.receipt_version', 2)
                ->pluck('receipt.incarnation')->all();
            self::assertEqualsCanonicalizing($seeder->incarnations, $receipts);
            self::assertSame(0, $fixture->watchdog()->tick(id: $id));
            $fixture->assertStatusWritesDenied();
        } finally {
            $fixture->close();
        }
    }

    #[Group('provisioning_pg')]
    public function test_drop_replays_only_the_original_intent_after_receipt_conflict(): void
    {
        $fixture = ProvisioningPgFixture::open();
        try {
            $db = $fixture->db;
            $pdo = $db->getPdo();
            $catalog = $fixture->app->make(PostgresProvisioningCatalog::class);
            $drops = $fixture->app->make(PostgresDropJournalRepository::class);
            $executor = $fixture->app->make(SagaStepExecutor::class);
            $verified = $fixture->verifiedSaga(simulation: true);
            $resource = $db->table(PostgresProvisioningCatalog::RESOURCES)->sole();
            $db->transaction(fn () => $catalog->advance($db, $verified, SagaState::RetryCleanup));
            $expired = $catalog->refresh($verified->id);
            $db->table(PostgresProvisioningCatalog::SAGAS)->where('id', $verified->id)
                ->update(['lease_expires_at' => $db->raw("clock_timestamp() - interval '1 second'")]);
            $current = $catalog->claim($verified->id);
            self::assertNotNull($current);
            $begin = fn (ProvisioningSaga $saga, object $claim) => $drops->beginPhysicalDrop($catalog, $saga, $claim, $saga->payload);
            self::assertRejected(fn () => $begin($expired, $resource), 'lease was lost');
            foreach (['recovery_generation' => 'recovery generation', 'incarnation' => 'Cannot fence'] as $key => $reason) {
                $wrong = clone $resource;
                $wrong->{$key} = UuidV7::generate();
                self::assertRejected(fn () => $begin($current, $wrong), $reason);
            }
            $journal = $db->table('provisioning.tenant_pg_lifecycle_operations');
            $outbox = $db->table('provisioning.tenant_pg_lifecycle_outbox');
            self::assertSame(0, $journal->count());
            $begin($current, $resource);
            $intent = (clone $journal)->sole();
            self::assertSame($current->id.':'.$current->attempt, $intent->operation_key);
            self::assertSame('running', $intent->status);
            self::assertSame(1, $intent->receipt_version);
            self::assertSame($resource->incarnation, $intent->incarnation);
            self::assertSame($fixture->tenantDatabases()[$resource->database_name], $intent->database_oid);
            self::assertSame('deleting', $db->table(PostgresProvisioningCatalog::RESOURCES)->sole()->status);
            self::assertSame(0, $outbox->count());
            $fixture->assertStatusWritesDenied();

            $target = (clone $journal)->where('id', $intent->id);
            self::assertSame(1, $target->update(['intent_digest' => hash('sha256', 'other')]));
            self::assertRejected(fn () => $begin($current, $resource), 'original drop intent');
            self::assertSame(1, $target->update(['intent_digest' => $intent->intent_digest]));
            $begin($current, $resource);
            self::assertSame($intent->id, (clone $journal)->sole()->id);

            // A conflicting receipt must roll back completion, even after the physical drop.
            $outbox->insert([
                'operation_id' => $intent->id, 'resource_ref' => $resource->resource_ref,
                'incarnation' => $resource->incarnation, 'effect' => 'none', 'receipt_version' => 1,
            ]);
            try {
                $executor->step($current);
                self::fail('A conflicting drop receipt was accepted.');
            } catch (QueryException $error) {
                self::assertSame('23505', $error->getCode());
                self::assertStringContainsString('tenant_pg_lifecycle_outbox', $error->getSql());
            }
            $fixture->assertStatusWritesDenied();
            self::assertSame(0, $fixture->physicalCount($resource->database_name));
            self::assertSame('running', (clone $journal)->sole()->status);
            self::assertSame(SagaState::RetryCleanup, $catalog->refresh($current->id)->state);
            self::assertSame('deleting', $db->table(PostgresProvisioningCatalog::RESOURCES)->sole()->status);
            self::assertSame(1, (clone $outbox)->where('operation_id', $intent->id)->where('receipt_version', 1)->delete());
            self::assertFalse($executor->step($catalog->refresh($current->id)));
            $fixture->assertStatusWritesDenied();
            $receipt = $outbox->sole();
            self::assertSame($intent->id, $receipt->operation_id);
            self::assertSame('dropped', $receipt->effect);
            self::assertSame(2, $receipt->receipt_version);
            self::assertSame('succeeded', $journal->sole()->status);
            self::assertSame(SagaState::DbCloning, $catalog->refresh($current->id)->state);
            self::assertNotSame($resource->incarnation, $db->table(PostgresProvisioningCatalog::RESOURCES)->sole()->incarnation);
            self::assertSame(1, $db->table('provisioning.tenant_pg_clusters')->sole()->database_count);
            self::assertSame($pdo, $db->getPdo());
        } finally {
            $fixture->close();
        }
    }

    private static function assertRejected(callable $action, string $reason): void
    {
        try {
            $action();
            self::fail('An invalid drop claim was accepted.');
        } catch (RuntimeException $error) {
            self::assertSame(RuntimeException::class, $error::class);
            self::assertStringContainsString($reason, $error->getMessage());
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
