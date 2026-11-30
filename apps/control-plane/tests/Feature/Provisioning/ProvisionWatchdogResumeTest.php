<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Provisioning;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\Provisioning\Infrastructure\PostgresProvisioningCatalog;
use FlexCrm\Modules\Provisioning\Application\SagaStepExecutor;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionedAccountReceipt;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use Illuminate\Database\DatabaseManager;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/ProvisionSagaIdempotencyTest.php';

final class ProvisionWatchdogResumeTest extends TestCase
{
    public function test_status_receipt_has_the_wire_schema_and_original_operation_id(): void
    {
        $id = UuidV7::generate();
        $operation = UuidV7::generate();
        $row = (object) [
            'id' => $id, 'operation_id' => $operation, 'signup_key' => 'signup:test', 'state' => SagaState::PostCloneHardened->value,
            'attempt_count' => 1, 'last_error_code' => null, 'capacity_released' => false,
            'lease_expires_at' => '2026-11-29 18:00:00+00',
        ];
        $result = (new ProvisionedAccountReceipt($row))->toArray(status: true);
        self::assertSame($operation, $result['operation_id']);
        self::assertSame(1, $result['attempt_count']);
        self::assertSame('2026-11-29T18:00:00.000000Z', $result['lease_expires_at']);
        self::assertSame('/internal/v1/provisioning/sagas/'.$id, $result['status_url']);
        $schema = json_decode(file_get_contents(dirname(__DIR__, 5).'/contracts/control-plane/wire/provisioning.schema.json'));
        $schema->{'$ref'} = '#/$defs/ProvisioningSagaStatus';
        self::assertTrue((new Validator())->validate((object) $result, $schema)->isValid());
        unset($result['lease_expires_at']);
        self::assertFalse((new Validator())->validate((object) $result, $schema)->isValid());
    }

    #[Group('provisioning_pg')]
    public function test_watchdog_skips_locked_saga_then_resumes_expired_post_clone_lease(): void
    {
        $fixture = ProvisioningPgFixture::open();
        $manager = $fixture->app->make(DatabaseManager::class);
        try {
            $id = $fixture->admit(ProvisioningTestInput::payload())['saga_id'];
            $db = $fixture->db;
            $saga = $db->table(PostgresProvisioningCatalog::SAGAS)->where('id', $id);
            $lease = UuidV7::generate();
            $saga->update(['lease_owner' => $lease, 'lease_expires_at' => $db->raw("pg_catalog.now() + interval '5 minutes'")]);
            $executor = $fixture->app->make(SagaStepExecutor::class);
            foreach ([SagaState::Received, SagaState::QuotaReserved, SagaState::ClusterSelected, SagaState::DbCloning] as $state) {
                $current = ProvisioningSaga::fromRow($saga->first());
                self::assertSame($state, $current->state);
                self::assertTrue($executor->step($current));
            }
            $hardened = $saga->first();
            self::assertSame(SagaState::PostCloneHardened->value, $hardened->state);
            self::assertSame(1, $fixture->physicalCount($hardened->database_name));
            self::assertSame(0, $fixture->watchdog()->tick(id: $id));
            $saga->update(['lease_expires_at' => $db->raw("pg_catalog.now() - interval '1 second'")]);

            $config = $fixture->app->make('config');
            $config->set('database.connections.saga_locked_test', $config->get('database.connections.control_plane'));
            $locker = $manager->connection('saga_locked_test');
            $locker->beginTransaction();
            try {
                self::assertNotNull($locker->table(PostgresProvisioningCatalog::SAGAS)->where('id', $id)->lockForUpdate()->first());
                self::assertSame(0, $fixture->watchdog()->tick(id: $id));
            } finally {
                $locker->rollBack();
            }
            self::assertSame(1, $fixture->watchdog()->tick(id: $id));
            $status = $fixture->status($id);
            self::assertSame('COMPLETED', $status['state']);
            self::assertSame(1, $status['attempt_count']);
            self::assertSame($hardened->database_name, $status['db_name']);
            self::assertSame(1, $fixture->physicalCount($status['db_name']));
        } finally {
            $manager->purge('saga_locked_test');
            $fixture->close();
        }
    }
}
