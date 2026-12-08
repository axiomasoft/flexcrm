<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use App\Operations\OperationReceiptStore;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

require_once __DIR__.'/WakeupAndSavedViewsPostgresTestCase.php';

#[Group('pg-integration')]
final class OperationReceiptTest extends WakeupAndSavedViewsPostgresTestCase
{
    public function test_actor_receipt_has_one_transactional_winner_and_expires_after_a_day(): void
    {
        $store = new OperationReceiptStore();
        $key = str_repeat('r', 255);
        $digest = JcsDigest::ofCanonical('{"title":"owned"}')->value;
        $result = new OperationResultEnvelope(201, ['taskId' => UuidV7::generate()]);
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('DB_HOST'), getenv('DB_PORT'), getenv('DB_DATABASE'));
        $competitor = new PostgresConnection(new PDO($dsn, 'crm_core_runtime', getenv('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME')), getenv('DB_DATABASE'));
        $fence = fn ($db) => $store->fence($db, 'tasks.tasks.create', $key, $digest, $this->actor);
        $save = fn ($db) => $store->store($db, 'tasks.tasks.create', $key, $digest, $this->actor, $result);
        $this->tenantTx($this->runtime, function ($db) use ($competitor, $fence, $save): void {
            self::assertNull($fence($db));
            $this->tenantTx($competitor, function ($other) use ($fence): void {
                $other->statement("SET LOCAL statement_timeout = '500ms'");
                try {
                    $fence($other);
                    self::fail('Concurrent fence accepted');
                } catch (DomainProblem $problem) {
                    self::assertSame('protocol.command_in_progress', $problem->errorCode);
                    self::assertSame(409, $problem->httpStatus());
                }
            });
            $save($db);
        });
        $receipt = $this->tenantTx($competitor, $fence);
        self::assertTrue($receipt->replayed);
        self::assertSame(201, $receipt->httpStatus);
        self::assertSame($result->payload, $receipt->payload);
        foreach ([['tasks.tasks.update', $digest, $this->actor], ['tasks.tasks.create', JcsDigest::ofCanonical('{}')->value, $this->actor], ['tasks.tasks.create', $digest, UuidV7::generate()]] as [$op, $hash, $principal]) {
            try {
                $this->tenantTx($competitor, fn ($db) => $store->fence($db, $op, $key, $hash, $principal));
                self::fail('Mismatching receipt accepted');
            } catch (DomainProblem $problem) {
                self::assertSame('protocol.idempotency_payload_mismatch', $problem->errorCode);
            }
        }
        self::assertNull($this->tenantTx($competitor, $fence, actor: UuidV7::generate()));
        try {
            $this->tenantTx($competitor, function ($db) use ($store, $digest, $result): void {
                $store->store($db, 'tasks.tasks.create', 'rollback', $digest, $this->actor, $result);
                throw new RuntimeException('fixture rollback');
            });
        } catch (RuntimeException $error) {
            self::assertSame('fixture rollback', $error->getMessage());
        }
        $this->tenantTx($this->runtime, function ($db) use ($store, $digest): void {
            self::assertNull($store->fence($db, 'tasks.tasks.create', 'rollback', $digest, $this->actor));
        });
        $rows = $this->admin->table('integration.idempotency_keys')->where('account_id', $this->account);
        self::assertSame(1, $rows->count());
        self::assertTrue((bool) $this->admin->scalar("SELECT expires_at - created_at BETWEEN interval '23 hours 59 minutes' AND interval '24 hours 1 minute' FROM integration.idempotency_keys WHERE account_id = ?", [$this->account]));
        $rows->update(['expires_at' => '2000-01-01']);
        $this->tenantTx($competitor, function ($db) use ($fence, $save): void {
            self::assertNull($fence($db));
            $save($db);
        });
        self::assertSame(1, $rows->delete());
        self::assertFalse((bool) $this->runtime->scalar("SELECT has_table_privilege(current_user, 'integration.idempotency_keys', 'SELECT')"));
        self::assertFalse((bool) $this->worker->scalar("SELECT has_function_privilege(current_user, 'integration.fence_operation_v1(text,text,bytea,uuid)', 'EXECUTE')"));
    }
}
