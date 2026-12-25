<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Integration;

use Closure;
use ControLLM\Catalog\Ed25519SnapshotSigner;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Exceptions\UnprovableUpperBoundException;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Central\Providers\AiMeteringAuthorityServiceProvider;
use FlexCrm\Central\Providers\TarifflerMigrationPrunerServiceProvider;
use FlexCrm\Modules\AiMetering\Application\Actions\AuthorizeDispatchAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReleaseCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReserveCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\SweepReservationsAction;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Infrastructure\AiMeteringServiceProvider;
use FlexCrm\Modules\AiMetering\Infrastructure\FlexCrmAiCreditsMeterDefinition;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\TarifflerCreditsRepository;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\FlexCrmUsageTransitionGuard;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\PostgresConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use Packman\Plugins\Contracts\Contributions\Extensions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Contracts\UsageTransitionGuard;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Usage\DispatchReservation;

#[Group('pg-integration')]
final class ReleaseTransactionQ16cPostgresTest extends TestCase
{
    public function test_z11_release_missing_evidence_stale_version_pre_commit_abort_and_post_commit_replay_on_pg19(): void
    {
        $this->withCentralPg19(function (
            Application $app,
            PostgresConnection $control,
            PostgresConnection $observer,
            MeteringScope $scope,
            array $funding,
        ): void {
            self::assertInstanceOf(FlexCrmUsageTransitionGuard::class, $app->make(UsageTransitionGuard::class));
            self::assertNotSame(
                $control->scalar('SELECT pg_catalog.pg_backend_pid()', [], false),
                $observer->scalar('SELECT pg_catalog.pg_backend_pid()', [], false),
                'Observer must use an independent PostgreSQL backend connection.',
            );

            // 1. Reserve 500 credits (prompt=3 + max_output=2 -> 500 minor credits), authorize dispatch, expire lease -> pending_reconciliation / unknown.
            $attempt = strtoupper((string) Str::uuid7());
            $reserveInput = [
                'provider' => 'provider',
                'model' => 'model',
                'prompt_tokens' => 3,
                'max_output_tokens' => 2,
                'max_credits_per_run' => '10000',
                'attempt_key' => $attempt,
            ];
            $reserved = $app->make(ReserveCreditsAction::class)->execute($this->meteringRequest($scope, $reserveInput, 'q16c-reserve-idem'));
            $reservationId = $reserved->data['reservation_id'];
            self::assertSame('500', $reserved->data['reserved_credits_minor']);

            $dispatch = $app->make(AuthorizeDispatchAction::class)->execute($this->meteringRequest($scope, [
                'reservation_id' => $reservationId,
                'attempt_key' => $attempt,
            ], 'q16c-dispatch-idem'));
            self::assertTrue($dispatch->data['dispatch_authorized']);
            $dispatchFence = $dispatch->data['dispatch_fence'];

            $control->table('entitlements.trf_reservations')->where('id', $reservationId)
                ->update(['lease_until' => CommandJournal::now($control)->modify('-1 second')]);
            self::assertSame(1, $app->make(SweepReservationsAction::class)->execute());

            $hold = $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->first();
            self::assertNotNull($hold);
            self::assertSame('pending_reconciliation', $hold->state);
            self::assertSame(3, (int) $hold->state_version);
            self::assertSame(3, (int) $hold->fence);
            self::assertSame(strtolower($attempt), $hold->dispatch_attempt);
            self::assertSame('500', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));
            self::assertSame('0', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('used'));
            self::assertSame('unknown', $observer->table('ai_metering.cllm_metering_records')->where('tariffler_reservation_id', $reservationId)->value('state'));
            self::assertSame(1, (int) $observer->table('ai_metering.cllm_policy_accounts')->where('account_id', $scope->account)->value('open_unknown_count'));

            $movementsBeforeRelease = $observer->table('entitlements.trf_movements')->count();
            $credits = $app->make(CreditReservations::class);
            self::assertInstanceOf(TarifflerCreditsRepository::class, $credits);
            $releaseAction = $app->make(ReleaseCreditsAction::class);

            // 2. Request release WITHOUT no_effect_evidence -> rejected fail-closed at Action (409) AND at Tariffler port (false / stale).
            try {
                $releaseAction->execute($this->meteringRequest($scope, [
                    'reservation_id' => $reservationId,
                    'attempt_key' => $attempt,
                ], 'q16c-release-no-evidence'));
                self::fail('Release without no_effect_evidence on pending_reconciliation must fail.');
            } catch (DomainProblem $problem) {
                self::assertSame(409, $problem->httpStatus());
            }

            $noEvidenceClosure = $credits->prepareRelease($scope, $hold, hash('sha256', 'q16c-direct-no-evidence'), null);
            $noEvidenceAccepted = $control->transaction(static fn (): bool => $noEvidenceClosure());
            self::assertFalse($noEvidenceAccepted, 'Tariffler must reject release without no-effect evidence once dispatched.');
            self::assertSame('pending_reconciliation', $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state'));
            self::assertSame('500', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));
            self::assertSame($movementsBeforeRelease, $observer->table('entitlements.trf_movements')->count());

            // 3. Request release WITH stale dispatch_fence (409) AND WITH stale state_version at Tariffler port (false / stale).
            $evidence = hash('sha256', 'q16c-confirmed-provider-no-effect');
            try {
                $releaseAction->execute($this->meteringRequest($scope, [
                    'reservation_id' => $reservationId,
                    'attempt_key' => $attempt,
                    'dispatch_fence' => $dispatchFence - 1,
                    'no_effect_evidence' => $evidence,
                ], 'q16c-release-stale-fence'));
                self::fail('Release with stale dispatch_fence must fail.');
            } catch (DomainProblem $problem) {
                self::assertSame(409, $problem->httpStatus());
            }

            $staleRow = clone $hold;
            $staleRow->state_version = (int) $hold->state_version - 1;
            $staleVersionClosure = $credits->prepareRelease($scope, $staleRow, hash('sha256', 'q16c-direct-stale-version'), $evidence);
            $staleVersionAccepted = $control->transaction(static fn (): bool => $staleVersionClosure());
            self::assertFalse($staleVersionAccepted, 'Tariffler must reject release with stale state_version.');
            self::assertSame('pending_reconciliation', $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state'));
            self::assertSame(3, (int) $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state_version'));
            self::assertSame('500', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));
            self::assertSame($movementsBeforeRelease, $observer->table('entitlements.trf_movements')->count());

            // 4. Invoking prepared release closure OUTSIDE an active client transaction -> fail-closed 503 unavailable.
            $outsideClosure = $credits->prepareRelease($scope, $hold, hash('sha256', 'q16c-outside-tx'), $evidence);
            try {
                $outsideClosure();
                self::fail('Prepared release closure must fail closed outside active transaction.');
            } catch (DomainProblem $problem) {
                self::assertSame(503, $problem->httpStatus());
            }
            self::assertSame('pending_reconciliation', $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state'));
            self::assertSame('500', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));

            // 5. Z11 pre-commit abort: execute prepared release inside client transaction, verify uncommitted vs observer isolation, then abort.
            $abortKey = hash('sha256', 'q16c-pre-commit-abort-key');
            $abortClosure = $credits->prepareRelease($scope, $hold, $abortKey, $evidence);
            try {
                $control->transaction(function () use ($control, $observer, $funding, $reservationId, $movementsBeforeRelease, $abortClosure): void {
                    self::assertTrue($abortClosure(), 'Prepared release should succeed inside active client transaction.');

                    // Inside uncommitted $control transaction, release is visible.
                    self::assertSame('released', $control->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state'));
                    self::assertSame('0', (string) $control->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));
                    self::assertSame($movementsBeforeRelease + 1, $control->table('entitlements.trf_movements')->count());

                    // On independent $observer connection, nothing is visible yet.
                    self::assertSame('pending_reconciliation', $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state'));
                    self::assertSame('500', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));
                    self::assertSame($movementsBeforeRelease, $observer->table('entitlements.trf_movements')->count());
                    self::assertSame(0, $observer->table('entitlements.trf_commands')->where('command_kind', DispatchReservation::NO_EFFECT)->where('result_code', CommandResultCode::Succeeded->value)->count());

                    throw new RuntimeException('Simulated Flex client abort before commit.');
                });
                self::fail('Expected pre-commit abort.');
            } catch (RuntimeException $e) {
                self::assertSame('Simulated Flex client abort before commit.', $e->getMessage());
            }

            // After rollback: neither Tariffler release nor AiMetering release was committed.
            self::assertSame('pending_reconciliation', $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state'));
            self::assertSame(3, (int) $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state_version'));
            self::assertSame(3, (int) $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('fence'));
            self::assertSame('500', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));
            self::assertSame($movementsBeforeRelease, $observer->table('entitlements.trf_movements')->count());
            self::assertSame(0, $observer->table('entitlements.trf_commands')->where('command_kind', DispatchReservation::NO_EFFECT)->where('result_code', CommandResultCode::Succeeded->value)->count());
            self::assertSame('unknown', $observer->table('ai_metering.cllm_metering_records')->where('tariffler_reservation_id', $reservationId)->value('state'));
            self::assertSame(1, (int) $observer->table('ai_metering.cllm_policy_accounts')->where('account_id', $scope->account)->value('open_unknown_count'));

            // 6. Commit valid release via ReleaseCreditsAction with original attempt/fence/evidence.
            $releaseRequest = $this->meteringRequest($scope, [
                'reservation_id' => $reservationId,
                'attempt_key' => $attempt,
                'dispatch_fence' => $dispatchFence,
                'no_effect_evidence' => $evidence,
            ], 'q16c-release-idem');
            $released = $releaseAction->execute($releaseRequest);
            self::assertFalse($released->replayed);
            self::assertSame(['reservation_id' => $reservationId, 'state' => 'released'], $released->data);

            $releasedHold = $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->first();
            self::assertNotNull($releasedHold);
            self::assertSame('released', $releasedHold->state);
            self::assertSame(4, (int) $releasedHold->state_version);
            self::assertSame(4, (int) $releasedHold->fence);
            self::assertSame('0', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));
            self::assertSame('0', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('used'));
            self::assertSame('100000', (string) $observer->scalar('SELECT (granted - held - used - expired)::text FROM entitlements.trf_pool_balances WHERE pool_id = ?', [$funding['pool']], false));
            self::assertSame($movementsBeforeRelease + 1, $observer->table('entitlements.trf_movements')->count());
            self::assertSame(1, $observer->table('entitlements.trf_commands')->where('command_kind', DispatchReservation::NO_EFFECT)->where('result_code', CommandResultCode::Succeeded->value)->count());
            self::assertSame('released', $observer->table('ai_metering.cllm_metering_records')->where('tariffler_reservation_id', $reservationId)->value('state'));
            self::assertSame(0, (int) $observer->table('ai_metering.cllm_policy_accounts')->where('account_id', $scope->account)->value('open_unknown_count'));

            // 7. Z11 post-commit lost response replay with original key -> returns same receipt, does not add balance or movements.
            $replayed = $releaseAction->execute($releaseRequest);
            self::assertTrue($replayed->replayed);
            self::assertEquals($released->data, $replayed->data);
            self::assertSame('0', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));
            self::assertSame('100000', (string) $observer->scalar('SELECT (granted - held - used - expired)::text FROM entitlements.trf_pool_balances WHERE pool_id = ?', [$funding['pool']], false));
            self::assertSame($movementsBeforeRelease + 1, $observer->table('entitlements.trf_movements')->count());
            self::assertSame(1, $observer->table('entitlements.trf_commands')->where('command_kind', DispatchReservation::NO_EFFECT)->where('result_code', CommandResultCode::Succeeded->value)->count());

            // 8. Rollback check («Проверка возврата»): direct port replay with committed command key returns true without adding balance;
            // a new key against the already-released reservation is rejected without modifying balance.
            $intentRow = $observer->table('ai_metering.cllm_external_effect_intents')->where('effect_kind', 'release')->first();
            self::assertNotNull($intentRow);
            $committedPortKey = hash('sha256', $intentRow->external_effect_key.':'.$hold->fence);
            $portReplay = $credits->prepareRelease($scope, $hold, $committedPortKey, $evidence);
            self::assertTrue($control->transaction(static fn (): bool => $portReplay()));
            self::assertSame('100000', (string) $observer->scalar('SELECT (granted - held - used - expired)::text FROM entitlements.trf_pool_balances WHERE pool_id = ?', [$funding['pool']], false));
            self::assertSame($movementsBeforeRelease + 1, $observer->table('entitlements.trf_movements')->count());

            $freshKeyAfterRelease = $credits->prepareRelease($scope, $releasedHold, hash('sha256', 'q16c-second-release-after-released'), $evidence);
            self::assertFalse($control->transaction(static fn (): bool => $freshKeyAfterRelease()));
            self::assertSame('100000', (string) $observer->scalar('SELECT (granted - held - used - expired)::text FROM entitlements.trf_pool_balances WHERE pool_id = ?', [$funding['pool']], false));
            self::assertSame($movementsBeforeRelease + 1, $observer->table('entitlements.trf_movements')->count());
        });
    }

    public function test_e41_unbounded_and_unknown_outcome_preserve_hold_on_pg19(): void
    {
        $this->withCentralPg19(function (
            Application $app,
            PostgresConnection $control,
            PostgresConnection $observer,
            MeteringScope $scope,
            array $funding,
        ): void {
            // E4.1/unbounded: model without enforced output bound cannot reserve or dispatch.
            $unboundedAttempt = strtoupper((string) Str::uuid7());
            try {
                $app->make(ReserveCreditsAction::class)->execute($this->meteringRequest($scope, [
                    'provider' => 'provider',
                    'model' => 'unbounded-model',
                    'prompt_tokens' => 3,
                    'max_output_tokens' => 2,
                    'max_credits_per_run' => '10000',
                    'attempt_key' => $unboundedAttempt,
                ], 'q16c-unbounded-idem'));
                self::fail('E4.1/unbounded model must be rejected before reserve/dispatch.');
            } catch (UnprovableUpperBoundException) {
                // Expected fail-closed rejection.
            }
            self::assertSame(0, $observer->table('entitlements.trf_reservations')->count());
            self::assertSame('0', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));

            // Unknown outcome (pending_reconciliation) without confirmed no-effect evidence keeps 500 held even if fallback attempt runs.
            $attempt1 = strtoupper((string) Str::uuid7());
            $reserved1 = $app->make(ReserveCreditsAction::class)->execute($this->meteringRequest($scope, [
                'provider' => 'provider',
                'model' => 'model',
                'prompt_tokens' => 3,
                'max_output_tokens' => 2,
                'max_credits_per_run' => '10000',
                'attempt_key' => $attempt1,
            ], 'q16c-attempt1-reserve'));
            $app->make(AuthorizeDispatchAction::class)->execute($this->meteringRequest($scope, [
                'reservation_id' => $reserved1->data['reservation_id'],
                'attempt_key' => $attempt1,
            ], 'q16c-attempt1-dispatch'));

            $control->table('entitlements.trf_reservations')->where('id', $reserved1->data['reservation_id'])
                ->update(['lease_until' => CommandJournal::now($control)->modify('-1 second')]);
            self::assertSame(1, $app->make(SweepReservationsAction::class)->execute());

            // Pre-dispatch release on a separate non-dispatched hold (attempt2) succeeds cleanly in tx while attempt1 remains held.
            $attempt2 = strtoupper((string) Str::uuid7());
            $reserved2 = $app->make(ReserveCreditsAction::class)->execute($this->meteringRequest($scope, [
                'provider' => 'provider',
                'model' => 'model',
                'prompt_tokens' => 3,
                'max_output_tokens' => 2,
                'max_credits_per_run' => '10000',
                'attempt_key' => $attempt2,
            ], 'q16c-attempt2-reserve'));
            self::assertSame('1000', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));

            $released2 = $app->make(ReleaseCreditsAction::class)->execute($this->meteringRequest($scope, [
                'reservation_id' => $reserved2->data['reservation_id'],
                'attempt_key' => $attempt2,
            ], 'q16c-attempt2-release'));
            self::assertFalse($released2->replayed);
            self::assertSame('released', $released2->data['state']);

            // Attempt2's 500 returned; attempt1's 500 remains held (unknown outcome does not release share).
            self::assertSame('500', (string) $observer->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));
            self::assertSame('pending_reconciliation', $observer->table('entitlements.trf_reservations')->where('id', $reserved1->data['reservation_id'])->value('state'));
            self::assertSame('released', $observer->table('entitlements.trf_reservations')->where('id', $reserved2->data['reservation_id'])->value('state'));
        });
    }

    /** @param array<string, mixed> $input */
    private function meteringRequest(MeteringScope $scope, array $input, string $idempotencyKey): MeteringRequest
    {
        return new MeteringRequest(
            $scope,
            hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
            WireDeadlineBudget::start(5_000),
            $input,
            $idempotencyKey,
        );
    }

    /**
     * @param Closure(Application, PostgresConnection, PostgresConnection, MeteringScope, array{account: string, company: string, meter: string, pool: string, window: string}): void $test
     */
    private function withCentralPg19(Closure $test): void
    {
        $guard = new TestGuardConfig('flexcrm', 'FLEXCRM_TEST_RUN_ID', 'FLEXCRM_TEST_ALLOWED_DB_HOSTS', [
            'cp' => '/\Aflexcrm_test_(?<run>[0-9a-f]{8})_p71_[0-9a-f]{8}\z/',
        ]);
        $host = $this->requireEnv('TEST_PGHOST');
        $guard->assertEnvironmentAndHost($host);
        $port = $this->requireEnv('TEST_PGPORT');
        $user = $this->requireEnv('TEST_PGUSERNAME');
        $password = getenv('TEST_PGPASSWORD') ?: '';
        $maintenance = $this->requireEnv('TEST_PGMAINTENANCE_DB');
        $admin = (new PostgresAdmin($host, $port, $maintenance, $user, $password))->catalog();
        $dbName = 'flexcrm_test_'.$guard->runId().'_p71_'.bin2hex(random_bytes(4));
        $provisioner = new GuardedPostgresProvisioner($guard, $admin, new TestRunJournal($guard));
        $provisioner->create($dbName);

        $connections = null;
        try {
            $pdo = (new PostgresAdmin($host, $port, $dbName, $user, $password))->catalog()->pdo();
            $pdo->exec('ALTER DATABASE "'.$dbName.'" OWNER TO cp_owner');
            $pdo->exec('CREATE SCHEMA integration AUTHORIZATION cp_owner');
            $pdo->exec('GRANT USAGE, CREATE ON SCHEMA integration TO cp_migrator');
            $centralPath = dirname(__DIR__, 5).'/apps/central';
            require_once $centralPath.'/app/Providers/TarifflerMigrationPrunerServiceProvider.php';
            require_once $centralPath.'/app/Providers/TarifflerMeteringAuthority.php';
            require_once $centralPath.'/app/Providers/AiMeteringAuthorityServiceProvider.php';
            $app = new Application($centralPath);
            $app->instance('config', new ConfigRepository([
                'app' => ['env' => 'testing', 'debug' => true, 'timezone' => 'UTC'],
                'packman' => ['schema' => ['auto_load_migrations' => false]],
                'tariffler' => require $centralPath.'/config/tariffler.php',
                'controllm' => require $centralPath.'/config/controllm.php',
                'database' => $this->databaseConfig($host, $port, $dbName),
            ]));
            $app->instance('events', new Dispatcher($app));
            $app->instance('files', new Filesystem());
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($app);

            $app->register(DatabaseServiceProvider::class);
            $app->singleton(StateMachineSqlGuard::class, static fn () => new StateMachineSqlGuard());
            $app->register(EntitlementsServiceProvider::class);
            $app->register(TarifflerMigrationPrunerServiceProvider::class);
            $app->register(AiMeteringAuthorityServiceProvider::class);
            $app->register(AiMeteringServiceProvider::class);
            $app->boot();

            $connections = $app->make(DatabaseManager::class);
            $repository = new DatabaseMigrationRepository($connections, 'integration.schema_migrations');
            $repository->setSource('control_plane');
            $repository->createRepository();
            $migrator = new Migrator($repository, $connections, $app->make('files'), $app->make('events'));
            $migrator->setConnection('control_plane');
            $migrations = [
                '2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php',
                '2026_01_01_000010_create_control_plane_entitlements_tariffler_tables.php',
                '2026_01_01_000011_create_control_plane_entitlements_host_tables.php',
                '2026_01_01_000012_wire_entitlement_snapshot_runtime.php',
                '2026_01_01_000013_allow_runtime_quota_wire_commands.php',
                '2026_07_01_000001_create_control_plane_ai_metering_tables.php',
                '2026_12_17_000001_expand_entitlements_tariffler_funding_contract.php',
                '2026_12_17_000002_allow_tariffler_binding_runtime_lock.php',
            ];
            $paths = array_map(static fn (string $f): string => $centralPath.'/database/migrations/'.$f, $migrations);
            self::assertCount(count($migrations), $migrator->run($paths));

            $app['config']->set('database.connections.p71_migrator', $app['config']->get('database.connections.control_plane'));
            foreach (['control_plane', 'control_plane::direct'] as $connName) {
                $app['config']->set([
                    "database.connections.{$connName}.username" => 'cp_worker',
                    "database.connections.{$connName}.password" => $this->requireEnv('FLEXCRM_DB_PASSWORD_CP_WORKER'),
                ]);
            }
            $connections->purge('control_plane::direct');
            $connections->purge('control_plane');

            /** @var PostgresConnection $control */
            $control = $connections->connection('control_plane');
            /** @var PostgresConnection $observer */
            $observer = $connections->connection('central');

            $funding = $this->seedFunding($app, $control);
            $key = $this->seedRateCard($connections->connection('p71_migrator'));
            $app['config']->set([
                'controllm.meter_id' => $funding['meter'],
                'controllm.rate_card_keys' => ['q16c-key' => $key],
                'controllm.model_limits' => ['provider:model' => ['max_context_tokens' => 20, 'hard_max_output_tokens' => 10]],
                'controllm.credits_per_usd' => '100',
            ]);

            $scope = new MeteringScope($funding['account'], $funding['company'], 'q16c');
            $test($app, $control, $observer, $scope, $funding);
        } finally {
            if ($connections !== null) {
                foreach (array_keys($connections->getConnections()) as $name) {
                    $connections->purge($name);
                }
            }
            $provisioner->drop($dbName, $dbName);
        }
    }

    /** @return array<string, mixed> */
    private function databaseConfig(string $host, string $port, string $dbName): array
    {
        $searchPath = ['provisioning', 'identity', 'entitlements', 'billing', 'ai_metering', 'integration', 'ext', 'pg_temp'];
        $base = static fn (string $role, string $password): array => [
            'driver' => 'pgsql',
            'host' => $host,
            'port' => $port,
            'database' => $dbName,
            'username' => $role,
            'password' => $password,
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => $searchPath,
            'sslmode' => 'disable',
        ];

        return [
            'default' => 'control_plane',
            'migrations' => 'integration.schema_migrations',
            'connections' => [
                'control_plane' => $base('cp_migrator', $this->requireEnv('FLEXCRM_DB_PASSWORD_CP_MIGRATOR')),
                'control_plane::direct' => $base('cp_migrator', $this->requireEnv('FLEXCRM_DB_PASSWORD_CP_MIGRATOR')),
                'central' => $base('cp_worker', $this->requireEnv('FLEXCRM_DB_PASSWORD_CP_WORKER')),
                'p71_maintenance' => $base('cp_maintenance', $this->requireEnv('FLEXCRM_DB_PASSWORD_CP_MAINTENANCE')),
            ],
        ];
    }

    /** @return array{account: string, company: string, meter: string, pool: string, window: string} */
    private function seedFunding(Application $app, PostgresConnection $db): array
    {
        $space = $app['config']->get('tariffler.space_id');
        $versions = $app->make(TariffCatalogSeeder::class)->seed();
        $account = new Ref('flexcrm', 'account', (string) Str::uuid7());
        $company = (string) Str::uuid7();
        $service = new Ref('flexcrm', 'service', 'provisioning');
        $evidence = new Ref('flexcrm', 'evidence', 'q16c-test');
        $basis = new Ref('flexcrm', 'billing_basis', 'q16c-included');
        $from = CommandJournal::now($db)->modify('-1 hour');
        $proof = static function (string $action, string $resource, string $key, array $input) use ($service, $space): AdminProof {
            $digest = AdminProof::digest($service, $service, $space, $action, $resource, $key, 0, $input);

            return new AdminProof($service, $service, $space, $action, $resource, $key, $digest, new DateTimeImmutable('+2 minutes'));
        };

        $assignment = $app->make(AssignPlan::class)->assign(
            $space, 'base:plan', $versions['solo'], $account, $from, null, 0, 'q16c-plan',
            $proof(AssignPlan::ACTION, 'base:plan', 'q16c-plan', AssignPlan::input($versions['solo'], $account, $from, null, $evidence,
                slot: 'base:plan', fundingMode: FundingMode::Direct, includedBasis: $basis)),
            $evidence, slot: 'base:plan', fundingMode: FundingMode::Direct, includedBasis: $basis,
        );
        self::assertNull($assignment->rejection);
        self::assertNotNull($assignment->resultRef);

        $funding = $app->make(ConfigureFunding::class);
        $definition = $app->make(Extensions::class)->handler(MeterDefinition::class, 'ai.credits');
        self::assertInstanceOf(FlexCrmAiCreditsMeterDefinition::class, $definition);
        $input = ConfigureFunding::meterInput('1', $definition);
        $meter = $funding->registerMeter($proof(ConfigureFunding::REGISTER_METER, 'ai.credits', 'q16c-meter', $input), '1', $definition);
        self::assertSame(CommandResultCode::Succeeded, $meter->resultCode);

        $args = [$account, $meter->resultRef, PoolMode::FiniteGrants, new FundingCalendar(new Ref('flexcrm', 'calendar', 'q16c-utc'), '1', 'UTC')];
        $pool = $funding->registerPool($proof(ConfigureFunding::REGISTER_POOL, 'q16c-pool', 'q16c-pool', ConfigureFunding::poolInput(...$args)), ...$args);
        self::assertSame(CommandResultCode::Succeeded, $pool->resultCode);

        $issue = ['initial', $account, '1', '100000', $from, null, $evidence];
        $grant = $app->make(GrantLedger::class)->issueGrant(
            $proof(GrantLedger::ISSUE_GRANT, $pool->resultRef, 'q16c-issue', GrantLedger::issueInput(...$issue)), ...$issue,
        );
        self::assertSame(CommandResultCode::Succeeded, $grant->resultCode);

        $args = [$assignment->resultRef, $basis, 'direct', $account, $meter->resultRef, $pool->resultRef, $from];
        $binding = $funding->bindPool($proof(ConfigureFunding::BIND_POOL, 'q16c-binding', 'q16c-bind', ConfigureFunding::bindingInput(...$args)), 0, ...$args);
        self::assertSame(CommandResultCode::Succeeded, $binding->resultCode);

        $windowId = (string) Str::uuid7();
        $db->table('entitlements.trf_stream_windows')->insert([
            'space_id' => $space,
            'id' => $windowId,
            'export_partition' => 'q16c',
            'period_ref' => 'q16c-month',
            'starts_at' => $from,
            'ends_at' => $from->modify('+1 day'),
            'basis_refs' => CanonicalJson::encode([$basis]),
        ]);
        $head = [
            'space_id' => $space,
            'authority_ref' => (new Ref('flexcrm', 'authority', 'global_identity'))->key(),
            'stream_scope_ref' => $account->key(),
            'epoch' => 1,
            'observed_through' => 1,
            'stream_gap' => false,
            'blocked' => false,
            'proof_policy_version' => '1',
        ];
        $app->make(DatabaseManager::class)->connection('p71_maintenance')->table('entitlements.trf_authority_heads')->insert([
            $head + ['head_kind' => 'stream', 'scope_key' => '*'],
            $head + ['head_kind' => 'subject', 'scope_key' => $service->key()],
        ]);
        $db->table('provisioning.cp_accounts')->insert([
            'id' => $account->externalId,
            'slug' => 'q16c-test',
            'signup_key' => 'q16c-test',
            'tenant_resource_ref' => 'q16c-test',
            'owner_identity_id' => (string) Str::uuid7(),
            'org_mode' => 'single',
            'base_plan_version' => $versions['solo'],
            'status' => 'active',
        ]);
        $db->table('provisioning.cp_control_routes')->insert([
            'account_id' => $account->externalId,
            'cluster_id' => (string) Str::uuid7(),
            'database_name' => 'acc_'.bin2hex(random_bytes(8)),
            'incarnation' => 'q16c',
            'route_revision' => '1',
            'recovery_generation' => bin2hex(random_bytes(16)),
            'route_state' => 'active',
            'pooler_dsn_ref' => 'q16c-test',
            'direct_dsn_ref' => 'q16c-test',
        ]);
        $app->make(DatabaseManager::class)->connection('p71_migrator')->transaction(static function (PostgresConnection $owner) use ($account, $company, $pool): void {
            $owner->statement('SET LOCAL ROLE cp_owner');
            $owner->table('ai_metering.cp_ai_budget_routes')->insert([
                'account_id' => $account->externalId,
                'company_id' => $company,
                'tariffler_pool_id' => $pool->resultRef,
            ]);
        });

        return [
            'account' => $account->externalId,
            'company' => $company,
            'meter' => $meter->resultRef,
            'pool' => $pool->resultRef,
            'window' => $windowId,
        ];
    }

    private function seedRateCard(PostgresConnection $db): string
    {
        $now = CommandJournal::now($db);
        $keys = sodium_crypto_sign_keypair();
        $card = (new Ed25519SnapshotSigner())->sign(new RateCardSnapshot(
            'q16c-card',
            'central',
            'q16c-key',
            $now->modify('-1 hour'),
            $now->modify('+1 hour'),
            [
                new RateCardEntry('provider', 'model', textInputMicrosPerMillion: 1_000_000, textOutputMicrosPerMillion: 1_000_000),
                new RateCardEntry('provider', 'unbounded-model', textInputMicrosPerMillion: 1_000_000, textOutputMicrosPerMillion: 1_000_000),
            ],
        ), base64_encode(sodium_crypto_sign_secretkey($keys)));
        $db->transaction(static function () use ($db, $card): void {
            $db->statement('SET LOCAL ROLE cp_owner');
            $db->table('ai_metering.cllm_rate_cards')->insert([
                [
                    'provider_model_key' => 'provider:model',
                    'valid_period' => '['.$card->validFrom->format('Y-m-d H:i:s.uP').','.$card->validUntil->format('Y-m-d H:i:s.uP').')',
                    'input_micros_per_1m' => 1_000_000,
                    'output_micros_per_1m' => 1_000_000,
                    'reasoning_micros_per_1m' => 0,
                    'payload_jcs' => (new JcsCanonicalizer())->canonicalize(json_encode($card->unsignedPayload(), JSON_THROW_ON_ERROR), true),
                    'ed25519_sig' => bin2hex(base64_decode($card->signature, true)),
                    'signing_key_id' => $card->keyId,
                ],
                [
                    'provider_model_key' => 'provider:unbounded-model',
                    'valid_period' => '['.$card->validFrom->format('Y-m-d H:i:s.uP').','.$card->validUntil->format('Y-m-d H:i:s.uP').')',
                    'input_micros_per_1m' => 1_000_000,
                    'output_micros_per_1m' => 1_000_000,
                    'reasoning_micros_per_1m' => 0,
                    'payload_jcs' => (new JcsCanonicalizer())->canonicalize(json_encode($card->unsignedPayload(), JSON_THROW_ON_ERROR), true),
                    'ed25519_sig' => bin2hex(base64_decode($card->signature, true)),
                    'signing_key_id' => $card->keyId,
                ],
            ]);
        });

        return base64_encode(sodium_crypto_sign_publickey($keys));
    }

    private function requireEnv(string $key): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            throw new RuntimeException('Missing metering test environment variable '.$key.'.');
        }

        return $value;
    }
}
