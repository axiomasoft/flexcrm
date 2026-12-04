<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests;

use FlexChassis\Runtime\SafeTenantRuntime;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\Actions\ReconcileMeteredDispatchAction;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\ControLlmWireMeteringAdapter;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\MeteringWireGateway;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\PostgresDispatchGuardRepository;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\ReceiptStore;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\TenantMeteringDatabase;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use stdClass;

#[Group('pg19')]
final class PostgresDispatchGuardTest extends ServiceComponentTestCase
{
    private const TABLE = 'ai.ai_llm_dispatch_guards';
    private TenantMeteringDatabase $database;
    private PostgresDispatchGuardRepository $guards;
    private WireContext $context;

    protected function setUp(): void
    {
        parent::setUp();
        $binding = $this->runtimeConnection()->selectOne(
            'SELECT incarnation, resource_ref, recovery_generation FROM public.tenant_binding WHERE singleton',
        );
        self::assertNotNull($binding);
        $account = (string) Str::uuid7();
        $prefix = 'proxyma.policy.project_defaults.';
        config([
            $prefix.'tenant_account_id' => $account,
            $prefix.'tenant_incarnation' => $binding->incarnation,
            $prefix.'tenant_resource_ref' => $binding->resource_ref,
            $prefix.'tenant_recovery_generation' => $binding->recovery_generation,
        ]);
        $this->database = $this->app->make(TenantMeteringDatabase::class);
        $this->guards = new PostgresDispatchGuardRepository($this->database);
        $this->context = WireContext::fromClaims([
            'account_id' => $account, 'incarnation' => $binding->incarnation,
            'company_id' => (string) Str::uuid7(), 'company_mode' => 'scoped',
            'actor_id' => (string) Str::uuid7(), 'active_role_id' => (string) Str::uuid7(),
            'active_role_slug' => 'company_owner', 'role_revision' => 1,
            'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => 1,
            'issuer_cell' => 'ai', 'audience_cell' => 'central', 'issued_at_unix_ms' => time() * 1000,
            'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ], new WireHeaderConfig('FlexCrm', 'ai', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'));
    }

    public function test_replay_aborts_an_authorized_guard_and_prevents_later_acquisition(): void
    {
        [$reservation, $attempt] = $this->prepare();
        $this->guards->mark($this->context, $reservation, $attempt, 'aborted_replayed');
        self::assertFalse($this->guards->acquire($this->context, $reservation, $attempt));
        $row = $this->guardRow($attempt);
        self::assertSame('aborted_replayed', $row->dispatch_state);
        self::assertNotNull($row->last_replayed_at);
    }

    public function test_two_database_sessions_can_claim_the_exact_reservation_only_once(): void
    {
        [$reservation, $attempt] = $this->prepare();
        $manager = new DatabaseManager($this->app, new ConnectionFactory($this->app));
        $secondDatabase = new TenantMeteringDatabase($manager, $this->app->make(SafeTenantRuntime::class));
        $secondGuard = new PostgresDispatchGuardRepository($secondDatabase);
        try {
            self::assertNotSame(
                $this->database->connection()->scalar('SELECT pg_backend_pid()', [], false),
                $secondDatabase->connection()->scalar('SELECT pg_backend_pid()', [], false),
            );
            self::assertFalse($secondGuard->acquire($this->context, (string) Str::uuid7(), $attempt));
            self::assertTrue($this->guards->acquire($this->context, $reservation, $attempt));
            self::assertFalse($secondGuard->acquire($this->context, $reservation, $attempt));
            $secondGuard->mark($this->context, $reservation, $attempt, 'aborted_replayed');
            $row = $this->guardRow($attempt);
            self::assertSame('dispatching', $row->dispatch_state);
            self::assertNotNull($row->last_replayed_at);
        } finally {
            $manager->disconnect('pgsql');
        }
    }

    public function test_receipt_store_leaves_no_file_inside_transactions_and_publishes_canonical_bytes_at_tx0(): void
    {
        $db = $this->database->connection();
        $store = $this->app->make(ReceiptStore::class);
        $directory = sys_get_temp_dir().'/p71-receipts-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($directory, 0700));
        config(['proxyma.policy.project_defaults.metering_receipt_directory' => $directory]);
        $effect = str_repeat('a', 64);
        $receipt = ['physical_call_id' => 'provider-job', 'dispatch_fence' => 2];
        $path = $directory.'/'.$effect.'.json';
        try {
            $db->beginTransaction();
            try {
                $this->assertReceiptTransactionRejected($store, $effect, $receipt);
            } finally {
                $db->rollBack();
            }
            $pdo = $db->getPdo();
            $pdo->beginTransaction();
            try {
                $this->assertReceiptTransactionRejected($store, $effect, $receipt);
            } finally {
                $pdo->rollBack();
            }
            self::assertSame(['.', '..'], scandir($directory));
            $digest = $store->persist($effect, $receipt);
            $canonical = '{"dispatch_fence":2,"physical_call_id":"provider-job"}';
            self::assertSame(hash('sha256', $canonical), $digest);
            self::assertSame($canonical, file_get_contents($path));
            self::assertSame($digest, $store->persist($effect, array_reverse($receipt, true)));
            self::assertSame(['.', '..', $effect.'.json'], scandir($directory));
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    public function test_verified_no_effect_releases_a_durable_unknown_guard(): void
    {
        [$reservation, $attempt] = $this->prepare();
        self::assertTrue($this->guards->acquire($this->context, $reservation, $attempt));
        $this->guards->mark($this->context, $reservation, $attempt, 'unknown');
        $effect = str_repeat('a', 64);
        $evidence = str_repeat('b', 64);
        $binding = ['reservation_id' => $reservation, 'attempt_key' => $attempt];
        $releasePayload = $binding + ['no_effect_evidence' => $evidence, 'dispatch_fence' => 3];
        $receipt = static fn (array $data): WireReceipt =>
            new WireReceipt($reservation, JcsDigest::ofCanonical('{}'), WireResult::applied((object) $data));
        $wire = $this->createMock(MeteringWireGateway::class);
        $operations = [];
        $wire->expects(self::exactly(2))->method('call')->willReturnCallback(
            function (WireContext $context, string $operation, string $key, array $payload) use (
                &$operations, $binding, $releasePayload, $effect, $receipt, $attempt,
            ): WireReceipt {
                $operations[] = $operation;
                self::assertSame(0, $this->database->connection()->transactionLevel());
                self::assertSame('unknown', $this->guardRow($attempt)->dispatch_state);
                if ($operation === 'status-v2') {
                    self::assertSame($binding, $payload);
                    return $receipt($binding + ['state' => 'unknown', 'dispatch_fence' => 3, 'external_effect_key' => $effect]);
                }
                self::assertSame('release-v2', $operation);
                self::assertSame($releasePayload, $payload);
                return $receipt($binding + ['state' => 'released']);
            },
        );
        $store = $this->app->make(ReceiptStore::class);
        $adapter = new ControLlmWireMeteringAdapter($wire, $this->guards, $store);
        $action = new ReconcileMeteredDispatchAction($wire, $adapter, $this->guards, $store);
        $result = $action->execute($this->context, $reservation, $attempt, static function (string $lookup) use ($effect, $evidence): array {
            self::assertSame($effect, $lookup);
            return ['no_effect_evidence' => $evidence];
        });
        self::assertSame(['status-v2', 'release-v2'], $operations);
        self::assertSame('released', $result['state']);
        self::assertSame('settled', $this->guardRow($attempt)->dispatch_state);
    }

    private function prepare(): array
    {
        $reservation = (string) Str::uuid7();
        $attempt = (string) Str::uuid7();
        $this->guards->prepare($this->context, (string) Str::uuid7(), (string) Str::uuid7(), $reservation, $attempt);
        return [$reservation, $attempt];
    }

    private function guardRow(string $attempt): stdClass
    {
        $row = $this->database->run($this->context, static fn ($db) => $db->table(self::TABLE)->where('attempt_key', $attempt)->first());
        self::assertInstanceOf(stdClass::class, $row);
        return $row;
    }

    private function assertReceiptTransactionRejected(ReceiptStore $store, string $effect, array $receipt): void
    {
        try {
            $store->persist($effect, $receipt);
            self::fail('Opening a transaction must prevent receipt publication.');
        } catch (LogicException $failure) {
            self::assertSame('LLM provider operations and receipt storage require Tx0.', $failure->getMessage());
        }
    }
}
