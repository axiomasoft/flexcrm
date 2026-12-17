<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Quotas;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexCrm\ControlPlane\Tests\Feature\Entitlements\EntitlementsDatabaseFixture;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\TarifflerFiniteGrantCoordinator as FiniteGrantCoordinator;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\TarifflerStorageGaugeRecorder as StorageGaugeRecorder;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use InvalidArgumentException;
use LogicException;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Data\PreparedReserveCommand;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;

require_once dirname(__DIR__, 5).'/modules/central/Entitlements/src/Domain/QuotaMetrics.php';
require_once dirname(__DIR__, 5).'/modules/central/Entitlements/src/Application/Ports/DeadlineClock.php';
require_once dirname(__DIR__, 5).'/modules/central/Entitlements/src/Infrastructure/Wire/WireDeadlineAdapter.php';
require_once dirname(__DIR__, 5).'/modules/central/Entitlements/src/Infrastructure/Quotas/TarifflerStorageGaugeRecorder.php';

#[Group('quota-unit')]
final class ClassDStorageGaugeLegalHoldSplitTest extends TestCase
{
    private const string ACCOUNT = '01940000-0000-7000-8000-000000000001';
    private const string WINDOW = '01940000-0000-7000-8000-000000000002';

    public function test_two_series_preserve_their_own_exact_values_and_partitions(): void
    {
        $call = $this->call();
        [$active, $legal] = StorageGaugeRecorder::samples($call);
        self::assertSame('storage.active_bytes', $active->series->type);
        self::assertSame('storage.legal_hold_bytes', $legal->series->type);
        self::assertSame('2147483648', $active->byteLevel);
        self::assertSame('9663676416', $legal->byteLevel);
        self::assertSame('9007199254740993', $active->position->sequence);
        self::assertNotSame($active->position->partition, $legal->position->partition);
        self::assertSame($active->position->digest, StorageGaugeRecorder::samples($call)[0]->position->digest);

        StorageGaugeRecorder::assertUploadWithinLimit($active->byteLevel, '1073741824', '10');
        StorageGaugeRecorder::assertUploadWithinLimit('9663676416', '1073741824', '10');
        $this->expectExceptionObject(new WireError('quota_exceeded', 402, 'The upload would exceed the active storage limit.'));
        StorageGaugeRecorder::assertUploadWithinLimit('10200547328', '1073741824', '10');
    }

    public function test_bytes_remain_exact_above_the_json_integer_range(): void
    {
        StorageGaugeRecorder::assertUploadWithinLimit('9007199254740991', '1', '8388608');
        $this->expectExceptionCode(402);
        StorageGaugeRecorder::assertUploadWithinLimit('9007199254740992', '1', '8388608');
    }

    #[DataProvider('invalidQuantities')]
    public function test_noncanonical_inputs_fail_at_the_storage_boundary(mixed $bad): void
    {
        $this->expectException(InvalidArgumentException::class);
        StorageGaugeRecorder::assertUploadWithinLimit($bad, '1', null);
    }

    public static function invalidQuantities(): iterable
    {
        yield [1.0];
        yield [1];
        yield ['-1'];
        yield ['01'];
        yield ['1.5'];
        yield ['1e3'];
        yield [str_repeat('9', 39)];
    }

    public function test_schema_rejects_non_string_amounts_and_unknown_fields(): void
    {
        $schema = json_decode(file_get_contents(dirname(__DIR__, 5).'/contracts/central/wire/quotas.schema.json'), flags: JSON_THROW_ON_ERROR);
        $validator = new Validator();
        $body = $this->call()->payload();
        self::assertTrue($validator->validate($body, $schema)->isValid());
        $body->active_bytes_str = 2147483648;
        self::assertFalse($validator->validate($body, $schema)->isValid());
        $body->active_bytes_str = '2147483648';
        $body->storage_total = '11811160064';
        self::assertFalse($validator->validate($body, $schema)->isValid());
    }

    public function test_dispatch_requires_a_fresh_tariffler_receipt_and_local_cas(): void
    {
        require_once dirname(__DIR__, 5).'/modules/central/Entitlements/src/Application/Ports/FiniteGrantStore.php';
        require_once dirname(__DIR__, 5).'/modules/central/Entitlements/src/Infrastructure/Quotas/TarifflerFiniteGrantCoordinator.php';
        $receipt = static fn (bool $replayed): ReservationReceipt => new ReservationReceipt(new CommandReceipt(
            self::ACCOUNT, new Ref('flexcrm', 'service', 'ai'), 'authorize_dispatch', 'dispatch-key',
            str_repeat('1', 64), CommandResultCode::Succeeded, $replayed, self::WINDOW, ['state' => 'dispatching'], new DateTimeImmutable(),
        ), committedDispatch: true);

        self::assertTrue(FiniteGrantCoordinator::mayDispatch($receipt(false), true));
        self::assertFalse(FiniteGrantCoordinator::mayDispatch($receipt(false), false));
        self::assertFalse(FiniteGrantCoordinator::mayDispatch($receipt(true), true));
    }

    public function test_quota_routes_match_the_wire_contract(): void
    {
        require_once dirname(__DIR__).'/Entitlements/TarifflerSchemaAndS21Test.php';
        $schema = json_decode(file_get_contents(dirname(__DIR__, 5).'/contracts/central/wire/quotas.schema.json'), true, flags: JSON_THROW_ON_ERROR);
        try {
            $app = EntitlementsDatabaseFixture::application();
            $router = $app->make('router');
            $router->getRoutes()->refreshNameLookups();
            $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
            foreach ($schema['x-operations'] as $name => $operation) {
                $route = $router->getRoutes()->getByName($name);
                self::assertSame(ltrim($operation['path'], '/'), $route?->uri());
                self::assertSame([$operation['method']], $route?->methods());
                self::assertTrue($operation['idempotencyRequired']);
                $response = $kernel->handle(\Illuminate\Http\Request::create($operation['path'], 'POST'));
                self::assertSame(401, $response->getStatusCode(), (string) $response->getContent());
            }
            self::assertSame([], $app['db']->getConnections());
        } finally {
            HandleExceptions::flushState($this);
        }
    }

    #[Group('pg-integration')]
    public function test_interrupted_pair_is_repaired_by_replay_with_the_original_payload(): void
    {
        require_once dirname(__DIR__).'/Entitlements/TarifflerSchemaAndS21Test.php';
        $fixture = new EntitlementsDatabaseFixture();
        try {
            [$app, $db] = $fixture->boot();
            $app->make(TariffCatalogSeeder::class)->seed();
            $space = new Ref('tariffler', 'space', $app['config']->get('tariffler.space_id'));
            $call = $this->call();
            [$active, $legal] = StorageGaugeRecorder::samples($call);
            $source = new Ref('flexcrm', 'storage_sampler', self::ACCOUNT);
            $this->seedWindow($db, $space, $source, $active, $legal);
            $recorder = $app->make(StorageGaugeRecorder::class);
            $app['config']->set('tariffler.retry.max_attempts', 2);
            $direct = CentralConnection::database(direct: true);
            $guard = $app->make(StateMachineSqlGuard::class);
            $tokens = [];
            $rolledBack = false;
            $app['events']->listen(TransactionRolledBack::class, static function (TransactionRolledBack $event) use ($direct, $guard, &$tokens, &$rolledBack): void {
                if ($event->connection !== $direct || count($tokens) !== 1) {
                    return;
                }
                self::assertFalse($direct->getPdo()->inTransaction());
                self::assertFalse($guard->isActive($direct));
                self::assertSame('', (string) $direct->scalar("SELECT current_setting('chassis.fsm_guard_token', true)"));
                self::assertSame('sealed', $direct->table('entitlements.trf_stream_windows')->where('id', self::WINDOW)->value('status'));
                self::assertSame(0, $direct->table('entitlements.trf_gauge_samples')->count());
                $rolledBack = true;
            });
            $direct->beforeExecuting(static function (string $sql) use ($direct, $guard, &$tokens, &$rolledBack): void {
                if (!str_starts_with($sql, 'update "trf_stream_windows" set "status"')) {
                    return;
                }
                if (count($tokens) === 1) {
                    self::assertTrue($rolledBack, 'The retry must follow a complete rollback.');
                }
                $token = $guard->currentToken($direct);
                self::assertNotNull($token);
                self::assertSame($token, $direct->scalar("SELECT current_setting('chassis.fsm_guard_token')"));
                self::assertNotContains($token, $tokens);
                $tokens[] = $token;
                if (count($tokens) === 1) {
                    // Fail inside the guarded UPDATE so StreamStore must restart the whole transaction.
                    $direct->statement("DO $$ BEGIN RAISE lock_not_available; END $$");
                }
            });

            try {
                $recorder->record($space, $this->call());
                self::fail('Recording succeeded without the legal-hold series binding.');
            } catch (CatalogRejection $error) {
                self::assertSame('gauge_series_unavailable', $error->getMessage());
            }
            self::assertCount(2, $tokens);
            self::assertFalse($guard->isActive($direct));
            self::assertSame('', (string) $direct->scalar("SELECT current_setting('chassis.fsm_guard_token', true)"));
            self::assertSame('open', $db->table('entitlements.trf_stream_windows')->where('id', self::WINDOW)->value('status'));
            self::assertSame(1, $db->table('entitlements.trf_gauge_samples')->count());
            try {
                $recorder->record($space, $this->call('9663676417'));
                self::fail('A different sample reused the original pair key.');
            } catch (WireError $error) {
                self::assertSame('idempotency_payload_mismatch', $error->errorCode);
            }

            $this->bind($db, $space, $source, $legal);
            self::assertFalse($recorder->record($space, $this->call()));
            self::assertTrue($recorder->record($space, $this->call()));
            self::assertCount(3, $tokens);
            self::assertFalse($guard->isActive($direct));
            $values = $db->table('entitlements.trf_gauge_samples')->pluck('byte_level', 'series_ref');
            self::assertCount(2, $values);
            self::assertSame('2147483648', (string) $values->get($active->series->key()));
            self::assertSame('9663676416', (string) $values->get($legal->series->key()));
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    #[Group('pg-integration')]
    public function test_finite_grant_prepared_execution_and_sweep_preserve_dispatching_custody(): void
    {
        require_once dirname(__DIR__).'/Entitlements/TarifflerSchemaAndS21Test.php';
        $fixture = new EntitlementsDatabaseFixture();
        try {
            [$app] = $fixture->boot();
            $db = $fixture->migrate(EntitlementsDatabaseFixture::QUOTA);
            $versions = $app->make(TariffCatalogSeeder::class)->seed();
            $space = new Ref('tariffler', 'space', $app['config']->get('tariffler.space_id'));
            $account = new Ref('flexcrm', 'account', UuidV7::generate());
            $service = new Ref('flexcrm', 'service', 'provisioning');
            $source = new Ref('flexcrm', 'ai', $account->externalId);
            $query = new AccessQuery($space, $service, $account, 'ai.credits.monthly');
            [$pool, $meter] = $this->seedFiniteGrant($app, $db, $query, $versions['solo']);
            $coordinator = $app->make(FiniteGrantCoordinator::class);

            $reserve = function (string $key, bool $verifyRollback = false) use ($app, $coordinator, $db, $query, $source, $pool, $meter): ReservationReceipt {
                $command = CommandIdentity::fromPayload($query->space, $source, ReserveUsage::ACTION, $key,
                    ReserveUsage::input($query, $meter, '10'));
                $prepared = $this->authorized($app, $db, $query, $command,
                    fn () => $coordinator->prepareReserve($command, $query, $meter, '10'));
                self::assertInstanceOf(PreparedReserveCommand::class, $prepared);
                self::assertSame(0, $db->transactionLevel());
                if ($verifyRollback) {
                    $this->assertPreparationRequiresTx0($db, fn () => $coordinator->prepareReserve($command, $query, $meter, '10'));
                    $legacy = $app['db']->connection('central');
                    try {
                        $legacy->transaction(fn () => $coordinator->executePreparedReserve($legacy, $prepared));
                        self::fail('A prepared reservation ran on a different connection.');
                    } catch (RuntimeException $error) {
                        self::assertStringContainsString('verified control plane', $error->getMessage());
                    }
                    $db->beginTransaction();
                    try {
                        self::assertSame(ReservationState::Held, $coordinator->executePreparedReserve($db, $prepared)->state);
                        self::assertSame('10', (string) $db->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('held'));
                    } finally {
                        $db->rollBack();
                    }
                    self::assertSame('0', (string) $db->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('held'));
                    $prepared = $this->authorized($app, $db, $query, $command,
                        fn () => $coordinator->prepareReserve($command, $query, $meter, '10'));
                }
                $receipt = $db->transaction(fn () => $coordinator->executePreparedReserve($db, $prepared));
                self::assertSame(CommandResultCode::Succeeded, $receipt->command->resultCode, $receipt->reason ?? '');
                self::assertSame(ReservationState::Held, $receipt->state);

                return $receipt;
            };
            $dispatch = function (ReservationReceipt $held, string $key) use ($app, $db, $query, $source): ReservationReceipt {
                $args = [$query, $held->reservationId, $held->stateVersion, $held->fence, $key];
                $command = CommandIdentity::fromPayload($query->space, $source, DispatchReservation::AUTHORIZE, $key,
                    DispatchReservation::input(...$args));
                $result = $this->authorized($app, $db, $query, $command,
                    fn () => $app->make(DispatchReservation::class)->authorizeDispatch($command, ...$args));
                self::assertTrue(FiniteGrantCoordinator::mayDispatch($result, true), $result->reason ?? '');
                self::assertSame($held->stateVersion + 1, $result->stateVersion);
                self::assertSame($held->fence + 1, $result->fence);
                $replay = $this->authorized($app, $db, $query, $command,
                    fn () => $app->make(DispatchReservation::class)->authorizeDispatch($command, ...$args));
                self::assertTrue($replay->command->replayed);
                self::assertFalse(FiniteGrantCoordinator::mayDispatch($replay, true));
                self::assertSame($result->fence, $replay->fence);
                self::assertFalse($app->make(StateMachineSqlGuard::class)->isActive($db));

                return $result;
            };

            $committed = $dispatch($reserve('settled-work', verifyRollback: true), 'dispatch-settled');
            $at = CommandJournal::now($db);
            $fact = new UsageFact($source, 'completed-usage', $committed->attempt, $meter, 'credit', '6', $at,
                $at->modify('+1 millisecond'), new Ref('flexcrm', 'evidence', 'quota-test'),
                workRef: 'settled-work', snapshotId: $committed->snapshotId);
            $id = $committed->reservationId;
            $command = CommandIdentity::fromPayload($space, $source, SettleUsage::SETTLE, 'commit-usage',
                SettleUsage::settleInput($query, $id, $fact));
            $this->assertPreparationRequiresTx0($db, fn () => $coordinator->prepareCommit($command, $query, $id, $fact));
            $prepared = $this->authorized($app, $db, $query, $command,
                fn () => $coordinator->prepareCommit($command, $query, $id, $fact));
            $result = $db->transaction(fn () => $coordinator->executePreparedCommit($db, $prepared));
            self::assertSame(CommandResultCode::Succeeded, $result->command->resultCode, $result->reason ?? '');
            self::assertSame('6', $result->included);
            self::assertFalse($result->command->replayed);

            $held = $reserve('expired-hold');
            $inFlight = $dispatch($reserve('expired-dispatch'), 'dispatch-expiring');
            $reservations = $db->table('entitlements.trf_reservations');
            $balance = $db->table('entitlements.trf_pool_balances')->where('pool_id', $pool);
            self::assertSame('20', (string) (clone $balance)->value('held'));
            self::assertSame(2, (clone $reservations)->whereIn('id', [$held->reservationId, $inFlight->reservationId])
                ->update(['lease_until' => $at->modify('-1 second')]));
            self::assertCount(2, $coordinator->sweep());
            self::assertSame(ReservationState::Expired->value, (clone $reservations)->where('id', $held->reservationId)->value('state'));
            self::assertSame(ReservationState::PendingReconciliation->value,
                (clone $reservations)->where('id', $inFlight->reservationId)->value('state'));
            self::assertSame('10', (string) (clone $balance)->value('held'));
            self::assertSame('6', (string) $balance->value('used'));
            self::assertSame([], $coordinator->sweep());
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    private function assertPreparationRequiresTx0(PostgresConnection $db, Closure $prepare): void
    {
        foreach ([$db, CentralConnection::database(direct: true)] as $connection) {
            try {
                $connection->transaction($prepare);
                self::fail('Usage preparation ran inside a transaction.');
            } catch (LogicException $error) {
                self::assertSame('Usage commands require an independent commit.', $error->getMessage());
            }

            $pdo = $connection->getPdo();
            $pdo->beginTransaction();
            try {
                self::assertSame(0, $connection->transactionLevel());
                $prepare();
                self::fail('Usage preparation ignored a raw PDO transaction.');
            } catch (LogicException $error) {
                self::assertSame('Usage commands require an independent commit.', $error->getMessage());
                self::assertTrue($pdo->inTransaction());
            } finally {
                $pdo->rollBack();
            }
        }
    }

    private function authorized(
        Application $app, PostgresConnection $db, AccessQuery $query, CommandIdentity $command, Closure $work,
    ): mixed {
        $now = CommandJournal::now($db);
        $grant = new AuthorityGrant(
            $query->space->externalId, $query->beneficiary->externalId, $query->actor->type, $query->actor->externalId,
            $command->kind, null, $command->operationKey, 1, 1, $now, $now->modify('+45 seconds'), $command->inputDigest,
        );

        return $app->make(AuthorityContext::class)->withVerifiedGrant($grant, $work);
    }

    /** @return array{string, string} */
    private function seedFiniteGrant(Application $app, PostgresConnection $db, AccessQuery $query, string $version): array
    {
        $space = $query->space->externalId;
        $account = $query->beneficiary;
        $evidence = new Ref('flexcrm', 'evidence', 'finite-grant-test');
        $basis = new Ref('flexcrm', 'billing_basis', 'test-included');
        $from = CommandJournal::now($db)->modify('-1 hour');
        $proof = static function (string $action, string $resource, string $key, array $input) use ($query, $space): AdminProof {
            $source = $query->actor;
            $digest = AdminProof::digest($source, $source, $space, $action, $resource, $key, 0, $input);

            return new AdminProof($source, $source, $space, $action, $resource, $key, $digest, new DateTimeImmutable('+1 minute'));
        };
        $assignment = $app->make(AssignPlan::class)->assign(
            $space, 'base:plan', $version, $account, $from, null, 0, 'assign-finite',
            $proof(AssignPlan::ACTION, 'base:plan', 'assign-finite', AssignPlan::input($version, $account, $from, null, $evidence,
                slot: 'base:plan', fundingMode: FundingMode::Direct, includedBasis: $basis)),
            $evidence, slot: 'base:plan', fundingMode: FundingMode::Direct, includedBasis: $basis,
        );
        self::assertNotNull($assignment->resultRef, $assignment->rejection ?? '');

        $meter = UuidV7::generate();
        $db->table('entitlements.trf_meters')->insert([
            'space_id' => $space, 'id' => $meter, 'meter_key' => 'test.credits', 'version' => '1', 'unit' => 'credit',
            'scale' => 0, 'aggregation' => 'additive', 'dimension_schema' => '{}', 'handler_id' => 'credits',
            'handler_version' => '1', 'digest' => str_repeat('0', 64),
        ]);
        $calendar = new FundingCalendar(new Ref('flexcrm', 'calendar', 'test-utc'), '1', 'UTC');
        $funding = $app->make(ConfigureFunding::class);
        $args = [$account, $meter, PoolMode::FiniteGrants, $calendar];
        $pool = $funding->registerPool(
            $proof(ConfigureFunding::REGISTER_POOL, 'test-finite-pool', 'register-finite', ConfigureFunding::poolInput(...$args)), ...$args,
        );
        self::assertSame(CommandResultCode::Succeeded, $pool->resultCode);
        $issue = ['initial', $account, '1', '100', $from, null, $evidence];
        $grant = $app->make(GrantLedger::class)->issueGrant(
            $proof(GrantLedger::ISSUE_GRANT, $pool->resultRef, 'grant-initial', GrantLedger::issueInput(...$issue)), ...$issue,
        );
        self::assertSame(CommandResultCode::Succeeded, $grant->resultCode);
        $args = [$assignment->resultRef, $basis, 'direct', $account, $meter, $pool->resultRef, $from];
        $binding = $funding->bindPool(
            $proof(ConfigureFunding::BIND_POOL, 'test-finite-binding', 'bind-finite', ConfigureFunding::bindingInput(...$args)), 0, ...$args,
        );
        self::assertSame(CommandResultCode::Succeeded, $binding->resultCode);
        $row = $db->table('entitlements.trf_pool_bindings')->where('space_id', $space)->sole();
        self::assertSame('exact_leaf', $row->scope_mode);
        self::assertSame([1 => $pool->resultRef], $funding->rankedPools($db, $space, $row));

        $db->table('entitlements.trf_stream_windows')->insert([
            'space_id' => $space, 'id' => UuidV7::generate(), 'export_partition' => 'test',
            'period_ref' => 'test-finite', 'starts_at' => $from, 'ends_at' => $from->modify('+2 days'),
            'basis_refs' => CanonicalJson::encode([$basis]),
        ]);
        $head = [
            'space_id' => $space, 'authority_ref' => (new Ref('flexcrm', 'authority', 'global_identity'))->key(),
            'stream_scope_ref' => $account->key(), 'epoch' => 1, 'observed_through' => 1,
            'stream_gap' => false, 'blocked' => false, 'proof_policy_version' => '1',
        ];
        $app['db']->connection('p31_maintenance')->table('entitlements.trf_authority_heads')->insert([
            $head + ['head_kind' => 'stream', 'scope_key' => '*'],
            $head + ['head_kind' => 'subject', 'scope_key' => $query->actor->key()],
        ]);

        return [$pool->resultRef, $meter];
    }

    private function seedWindow(PostgresConnection $db, Ref $space, Ref $source, GaugeSample ...$samples): void
    {
        $basis = new Ref('flexcrm', 'billing_basis', 'storage-test');
        $sources = [];
        foreach ($samples as $sample) {
            $sources[$sample->position->partition] = json_decode($source->key(), flags: JSON_THROW_ON_ERROR);
        }
        $db->table('entitlements.trf_stream_windows')->insert([
            'space_id' => $space->externalId, 'id' => self::WINDOW, 'export_partition' => 'storage', 'status' => 'sealed',
            'period_ref' => '2026-11', 'starts_at' => '2026-11-01T00:00:00Z', 'ends_at' => '2026-12-01T00:00:00Z',
            'basis_refs' => json_encode([$basis->key()], JSON_THROW_ON_ERROR), 'required_inputs' => json_encode($sources, JSON_THROW_ON_ERROR),
        ]);
        foreach ($samples as $sample) {
            $db->table('entitlements.trf_window_sources')->insert([
                'space_id' => $space->externalId, 'window_id' => self::WINDOW,
                'input_partition' => $sample->position->partition, 'source_ref' => $source->key(),
            ]);
        }
        $this->bind($db, $space, $source, $samples[0]);
    }

    private function bind(PostgresConnection $db, Ref $space, Ref $source, GaugeSample $sample): void
    {
        $meter = UuidV7::generate();
        $db->table('entitlements.trf_meters')->insert([
            'space_id' => $space->externalId, 'id' => $meter, 'meter_key' => $sample->series->type, 'version' => '1',
            'unit' => 'byte', 'scale' => 0, 'aggregation' => 'storage_gauge', 'dimension_schema' => '{}',
            'handler_id' => 'storage-gauge', 'handler_version' => '1', 'digest' => str_repeat('0', 64),
        ]);
        $db->table('entitlements.trf_window_series')->insert([
            'space_id' => $space->externalId, 'window_id' => self::WINDOW, 'series_ref' => $sample->series->key(),
            'meter_id' => $meter, 'source_ref' => $source->key(), 'basis_ref' => (new Ref('flexcrm', 'billing_basis', 'storage-test'))->key(),
            'metric' => 'latest',
        ]);
    }

    private function call(string $legalBytes = '9663676416'): WireCall
    {
        $body = [
            'account_id' => self::ACCOUNT, 'sampled_at' => '2026-11-30T12:34:56.123456Z',
            'source_seq' => '9007199254740993', 'active_window_id' => self::WINDOW, 'legal_hold_window_id' => self::WINDOW,
            'active_bytes_str' => '2147483648', 'legal_hold_bytes_str' => $legalBytes,
        ];
        $context = WireContext::fromClaims([
            'account_id' => self::ACCOUNT, 'incarnation' => 'inc-1', 'company_id' => null, 'company_mode' => 'system',
            'actor_id' => self::ACCOUNT, 'active_role_id' => null, 'active_role_slug' => null,
            'role_revision' => 0, 'policy_epoch' => 1, 'access_epoch' => 0, 'org_epoch' => 0,
            'issuer_cell' => 'files', 'audience_cell' => 'central',
            'issued_at_unix_ms' => 0, 'nonce' => str_repeat('0', 32), 'hop_count' => 0,
        ], new WireHeaderConfig(
            'FlexCrm', 'central', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central',
            signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode',
        ), accountLevel: true);
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($body, JSON_THROW_ON_ERROR), zeroFloat: true);

        return new WireCall(
            new WireOperation('cp.entitlements.record_storage_sample', 'POST', '/internal/v1/entitlements/record-storage-sample', accountLevel: true),
            self::ACCOUNT, 'sample-1', $context, JcsDigest::ofCanonical($canonical), 1000, WireDeadlineBudget::start(1000),
            '00-'.str_repeat('1', 32).'-'.str_repeat('2', 16).'-01', str_repeat('0', 64), $canonical,
        );
    }
}
