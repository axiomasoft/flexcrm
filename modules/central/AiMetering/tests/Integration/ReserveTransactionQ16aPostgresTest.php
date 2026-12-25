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
use FlexCrm\Modules\AiMetering\Application\Actions\ReserveCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Services\QuoteCredits;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\ProviderReceipt;
use FlexCrm\Modules\AiMetering\Infrastructure\AiMeteringServiceProvider;
use FlexCrm\Modules\AiMetering\Infrastructure\FlexCrmAiCreditsMeterDefinition;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\PostgresMeteringLedger;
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
use Tariffler\Quotas\Usage\ReserveUsage;

#[Group('pg-integration')]
final class ReserveTransactionQ16aPostgresTest extends TestCase
{
    public function test_z11_pre_commit_abort_post_commit_replay_and_rollback_check_on_pg19(): void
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

            $attempt = strtoupper((string) Str::uuid7());
            $input = [
                'provider' => 'provider',
                'model' => 'model',
                'prompt_tokens' => 1,
                'max_output_tokens' => 1,
                'max_credits_per_run' => '10000',
                'attempt_key' => $attempt,
            ];
            $request = new MeteringRequest(
                $scope,
                hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
                WireDeadlineBudget::start(5_000),
                $input,
                'q16a-z11-idem',
            );

            $realLedger = $app->make(PostgresMeteringLedger::class);
            $abortOnce = true;
            $observedUncommitted = false;

            $interceptedLedger = new class($realLedger, $control, $observer, $abortOnce, $observedUncommitted) implements MeteringLedger {
                public function __construct(
                    private readonly PostgresMeteringLedger $inner,
                    private readonly PostgresConnection $control,
                    private readonly PostgresConnection $observer,
                    private bool &$abortOnce,
                    private bool &$observedUncommitted,
                ) {}

                public function assertOutsideTransaction(): void { $this->inner->assertOutsideTransaction(); }
                public function assertBinding(MeteringScope $scope): void { $this->inner->assertBinding($scope); }
                public function transaction(MeteringScope $scope, string $attempt, ?WireDeadlineBudget $deadline, Closure $work): mixed { return $this->inner->transaction($scope, $attempt, $deadline, $work); }
                public function record(MeteringScope $scope, string $attempt, ?string $reservation = null): ?stdClass { return $this->inner->record($scope, $attempt, $reservation); }
                public function start(MeteringScope $scope, string $attempt): stdClass { return $this->inner->start($scope, $attempt); }
                public function policy(MeteringScope $scope): stdClass { return $this->inner->policy($scope); }
                public function route(MeteringScope $scope): stdClass { return $this->inner->route($scope); }
                public function monthlyUsage(string $route, ?string $exclude = null, ?string $admittedAt = null): array { return $this->inner->monthlyUsage($route, $exclude, $admittedAt); }
                public function publishCreditThresholds(stdClass $record, string $route, string $cap, string $credits): void { $this->inner->publishCreditThresholds($record, $route, $cap, $credits); }
                public function intent(stdClass $record, string $kind, ?MeteringRequest $request = null): ?stdClass { return $this->inner->intent($record, $kind, $request); }
                public function prepare(stdClass $record, MeteringRequest $request, string $kind, array $data = [], string $credits = '0'): stdClass { return $this->inner->prepare($record, $request, $kind, $data, $credits); }
                public function finish(stdClass $intent, array $result, bool $succeeded = true): void { $this->inner->finish($intent, $result, $succeeded); }
                public function pinReceipt(stdClass $record, ProviderReceipt $receipt): void { $this->inner->pinReceipt($record, $receipt); }
                public function expired(int $limit): array { return $this->inner->expired($limit); }

                public function update(stdClass $record, string $state, array $fields = []): void
                {
                    if ($state === 'reserved' && $this->abortOnce) {
                        $this->abortOnce = false;
                        // Inside the open client transaction: hold exists on $control, invisible on $observer.
                        TestCase::assertSame(1, $this->control->table('entitlements.trf_reservations')->count());
                        TestCase::assertSame('200', (string) $this->control->table('entitlements.trf_pool_balances')->value('held'));
                        TestCase::assertSame(1, $this->control->table('entitlements.trf_commands')->where('command_kind', ReserveUsage::ACTION)->count());

                        TestCase::assertSame(0, $this->observer->table('entitlements.trf_reservations')->count());
                        TestCase::assertSame('0', (string) $this->observer->table('entitlements.trf_pool_balances')->value('held'));
                        TestCase::assertSame(0, $this->observer->table('entitlements.trf_commands')->where('command_kind', ReserveUsage::ACTION)->count());
                        TestCase::assertSame('reserve_pending', $this->observer->table('ai_metering.cllm_metering_records')->where('id', $record->id)->value('state'));
                        TestCase::assertSame('pending', $this->observer->table('ai_metering.cllm_external_effect_intents')->where('metering_record_id', $record->id)->value('state'));
                        $this->observedUncommitted = true;

                        throw new RuntimeException('Z11 simulated crash after Tariffler hold before commit.');
                    }

                    $this->inner->update($record, $state, $fields);
                }
            };

            $action = new ReserveCreditsAction(
                $interceptedLedger,
                $app->make(CreditReservations::class),
                $app->make(QuoteCredits::class),
            );

            // 1. Z11 pre-commit abort: neither effect is visible externally and rollback undoes both.
            try {
                $action->execute($request);
                self::fail('Expected Z11 pre-commit abort.');
            } catch (RuntimeException $e) {
                self::assertSame('Z11 simulated crash after Tariffler hold before commit.', $e->getMessage());
            }
            self::assertTrue($observedUncommitted);
            self::assertSame(0, $control->transactionLevel());
            self::assertSame(0, $observer->table('entitlements.trf_reservations')->count());
            self::assertSame('0', (string) $observer->table('entitlements.trf_pool_balances')->value('held'));
            self::assertSame(0, $observer->table('entitlements.trf_commands')->where('command_kind', ReserveUsage::ACTION)->count());
            self::assertSame('reserve_pending', $observer->table('ai_metering.cllm_metering_records')->value('state'));
            self::assertNull($observer->table('ai_metering.cllm_metering_records')->value('tariffler_reservation_id'));
            self::assertSame('pending', $observer->table('ai_metering.cllm_external_effect_intents')->value('state'));

            // 2. Retry commits atomically; observer sees exactly 1 hold, 1 command, and reserved ledger state.
            $committed = $action->execute($request);
            self::assertFalse($committed->replayed);
            self::assertArrayHasKey('reservation_id', $committed->data);
            self::assertSame(1, $observer->table('entitlements.trf_reservations')->count());
            self::assertSame('held', $observer->table('entitlements.trf_reservations')->value('state'));
            self::assertSame('200', (string) $observer->table('entitlements.trf_pool_balances')->value('held'));
            self::assertSame(1, $observer->table('entitlements.trf_commands')->where('command_kind', ReserveUsage::ACTION)->count());
            self::assertSame('reserved', $observer->table('ai_metering.cllm_metering_records')->value('state'));
            self::assertSame($committed->data['reservation_id'], $observer->table('ai_metering.cllm_metering_records')->value('tariffler_reservation_id'));
            self::assertSame('succeeded', $observer->table('ai_metering.cllm_external_effect_intents')->value('state'));

            // 3. Z11 post-commit lost response -> replay with same key returns exact receipt, 1 hold total.
            $replayed = $action->execute($request);
            self::assertTrue($replayed->replayed);
            self::assertEquals($committed->data, $replayed->data);
            self::assertSame(1, $observer->table('entitlements.trf_reservations')->count());
            self::assertSame('200', (string) $observer->table('entitlements.trf_pool_balances')->value('held'));
            self::assertSame(1, $observer->table('entitlements.trf_commands')->where('command_kind', ReserveUsage::ACTION)->count());

            // 4. Rollback check (Проверка возврата): calling TarifflerCreditsRepository::prepareReserve directly
            // on the same connection with the same effectKey inside a tx returns the accepted reservation without a 2nd hold.
            $creditsRepo = $app->make(TarifflerCreditsRepository::class);
            $route = $realLedger->route($scope);
            $effectKey = $scope->effectKey($attempt, 'reserve');
            $directReserve = $creditsRepo->prepareReserve($scope, $route, '200', $effectKey);
            $replayedRow = $control->transaction(fn () => $directReserve($realLedger->policy($scope)));
            self::assertNotNull($replayedRow);
            self::assertSame($committed->data['reservation_id'], $replayedRow->id);
            self::assertSame(1, $observer->table('entitlements.trf_reservations')->count());
            self::assertSame('200', (string) $observer->table('entitlements.trf_pool_balances')->value('held'));
            self::assertSame(1, $observer->table('entitlements.trf_commands')->where('command_kind', ReserveUsage::ACTION)->count());

            // 5. E4.1/fallback: re-selecting another provider on the same attempt key fails closed without a new intent or hold.
            $fallbackInput = array_replace($input, ['provider' => 'provider-alt', 'model' => 'model-alt']);
            $fallbackRequest = new MeteringRequest(
                $scope,
                hash('sha256', json_encode($fallbackInput, JSON_THROW_ON_ERROR)),
                WireDeadlineBudget::start(5_000),
                $fallbackInput,
                'q16a-z11-idem',
            );
            try {
                $action->execute($fallbackRequest);
                self::fail('Provider re-selection under same attempt key must fail closed.');
            } catch (DomainProblem $problem) {
                self::assertSame(AiMeteringProblems::conflict()->errorCode, $problem->errorCode);
            }
            self::assertSame(1, $observer->table('ai_metering.cllm_external_effect_intents')->count());
            self::assertSame(1, $observer->table('entitlements.trf_reservations')->count());
            self::assertSame('200', (string) $observer->table('entitlements.trf_pool_balances')->value('held'));
        });
    }

    public function test_prepared_reserve_fails_closed_outside_client_transaction_and_unbounded_rejects_before_hold(): void
    {
        $this->withCentralPg19(function (
            Application $app,
            PostgresConnection $control,
            PostgresConnection $observer,
            MeteringScope $scope,
        ): void {
            $creditsRepo = $app->make(TarifflerCreditsRepository::class);
            $ledger = $app->make(PostgresMeteringLedger::class);
            $route = $ledger->route($scope);
            $policy = $ledger->policy($scope);

            // 1. Invoking the prepared reserve closure outside an open client transaction must fail closed.
            $reserve = $creditsRepo->prepareReserve($scope, $route, '200', $scope->effectKey('q16a-no-tx', 'reserve'));
            try {
                $reserve($policy);
                self::fail('Prepared reserve executed outside an open client transaction.');
            } catch (DomainProblem $problem) {
                self::assertSame(AiMeteringProblems::unavailable()->errorCode, $problem->errorCode);
            }
            self::assertSame(0, $observer->table('entitlements.trf_reservations')->count());
            self::assertSame('0', (string) $observer->table('entitlements.trf_pool_balances')->value('held'));
            self::assertSame(0, $observer->table('entitlements.trf_commands')->where('command_kind', ReserveUsage::ACTION)->count());

            // 2. E4.1/unbounded: model without enforced max_output_tokens rejects before reserve with 0 holds/records.
            $app['config']->set('controllm.model_limits', [
                'provider:model' => [
                    'max_context_tokens' => 20,
                    'hard_max_output_tokens' => 10,
                    'supports_max_output_tokens' => false,
                ],
            ]);
            $input = [
                'provider' => 'provider',
                'model' => 'model',
                'prompt_tokens' => 1,
                'max_output_tokens' => 1,
                'max_credits_per_run' => '10000',
                'attempt_key' => 'q16a-unbounded-pg19',
            ];
            $request = new MeteringRequest(
                $scope,
                hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
                WireDeadlineBudget::start(5_000),
                $input,
                'q16a-unbounded-idem',
            );
            try {
                $app->make(ReserveCreditsAction::class)->execute($request);
                self::fail('Unbounded model must be rejected before reserve.');
            } catch (UnprovableUpperBoundException) {
                // Expected E4.1/unbounded rejection before hold or dispatch.
            }
            self::assertSame(0, $observer->table('entitlements.trf_reservations')->count());
            self::assertSame(0, $observer->table('ai_metering.cllm_metering_records')->count());
            self::assertSame(0, $observer->table('ai_metering.cllm_external_effect_intents')->count());
        });
    }

    /**
     * @param Closure(Application, PostgresConnection, PostgresConnection, MeteringScope, array{account: string, company: string, meter: string, pool: string}): void $test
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

            // Switch control_plane & control_plane::direct to cp_worker, matching AiMeteringPostgresFixture::useWorkerConnection().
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
                'controllm.rate_card_keys' => ['q16a-key' => $key],
                'controllm.model_limits' => ['provider:model' => ['max_context_tokens' => 20, 'hard_max_output_tokens' => 10]],
                'controllm.credits_per_usd' => '100',
            ]);

            $scope = new MeteringScope($funding['account'], $funding['company'], 'q16a');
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

    /** @return array{account: string, company: string, meter: string, pool: string} */
    private function seedFunding(Application $app, PostgresConnection $db): array
    {
        $space = $app['config']->get('tariffler.space_id');
        $versions = $app->make(TariffCatalogSeeder::class)->seed();
        $account = new Ref('flexcrm', 'account', (string) Str::uuid7());
        $company = (string) Str::uuid7();
        $service = new Ref('flexcrm', 'service', 'provisioning');
        $evidence = new Ref('flexcrm', 'evidence', 'q16a-test');
        $basis = new Ref('flexcrm', 'billing_basis', 'q16a-included');
        $from = CommandJournal::now($db)->modify('-1 hour');
        $proof = static function (string $action, string $resource, string $key, array $input) use ($service, $space): AdminProof {
            $digest = AdminProof::digest($service, $service, $space, $action, $resource, $key, 0, $input);

            return new AdminProof($service, $service, $space, $action, $resource, $key, $digest, new DateTimeImmutable('+2 minutes'));
        };

        $assignment = $app->make(AssignPlan::class)->assign(
            $space, 'base:plan', $versions['solo'], $account, $from, null, 0, 'q16a-plan',
            $proof(AssignPlan::ACTION, 'base:plan', 'q16a-plan', AssignPlan::input($versions['solo'], $account, $from, null, $evidence,
                slot: 'base:plan', fundingMode: FundingMode::Direct, includedBasis: $basis)),
            $evidence, slot: 'base:plan', fundingMode: FundingMode::Direct, includedBasis: $basis,
        );
        self::assertNull($assignment->rejection);
        self::assertNotNull($assignment->resultRef);

        $funding = $app->make(ConfigureFunding::class);
        $definition = $app->make(Extensions::class)->handler(MeterDefinition::class, 'ai.credits');
        self::assertInstanceOf(FlexCrmAiCreditsMeterDefinition::class, $definition);
        $input = ConfigureFunding::meterInput('1', $definition);
        $meter = $funding->registerMeter($proof(ConfigureFunding::REGISTER_METER, 'ai.credits', 'q16a-meter', $input), '1', $definition);
        self::assertSame(CommandResultCode::Succeeded, $meter->resultCode);

        $args = [$account, $meter->resultRef, PoolMode::FiniteGrants, new FundingCalendar(new Ref('flexcrm', 'calendar', 'q16a-utc'), '1', 'UTC')];
        $pool = $funding->registerPool($proof(ConfigureFunding::REGISTER_POOL, 'q16a-pool', 'q16a-pool', ConfigureFunding::poolInput(...$args)), ...$args);
        self::assertSame(CommandResultCode::Succeeded, $pool->resultCode);

        $issue = ['initial', $account, '1', '100000', $from, null, $evidence];
        $grant = $app->make(GrantLedger::class)->issueGrant(
            $proof(GrantLedger::ISSUE_GRANT, $pool->resultRef, 'q16a-issue', GrantLedger::issueInput(...$issue)), ...$issue,
        );
        self::assertSame(CommandResultCode::Succeeded, $grant->resultCode);

        $args = [$assignment->resultRef, $basis, 'direct', $account, $meter->resultRef, $pool->resultRef, $from];
        $binding = $funding->bindPool($proof(ConfigureFunding::BIND_POOL, 'q16a-binding', 'q16a-bind', ConfigureFunding::bindingInput(...$args)), 0, ...$args);
        self::assertSame(CommandResultCode::Succeeded, $binding->resultCode);

        $db->table('entitlements.trf_stream_windows')->insert([
            'space_id' => $space,
            'id' => (string) Str::uuid7(),
            'export_partition' => 'q16a',
            'period_ref' => 'q16a-month',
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
            'slug' => 'q16a-test',
            'signup_key' => 'q16a-test',
            'tenant_resource_ref' => 'q16a-test',
            'owner_identity_id' => (string) Str::uuid7(),
            'org_mode' => 'single',
            'base_plan_version' => $versions['solo'],
            'status' => 'active',
        ]);
        $db->table('provisioning.cp_control_routes')->insert([
            'account_id' => $account->externalId,
            'cluster_id' => (string) Str::uuid7(),
            'database_name' => 'acc_'.bin2hex(random_bytes(8)),
            'incarnation' => 'q16a',
            'route_revision' => '1',
            'recovery_generation' => bin2hex(random_bytes(16)),
            'route_state' => 'active',
            'pooler_dsn_ref' => 'q16a-test',
            'direct_dsn_ref' => 'q16a-test',
        ]);
        $app->make(DatabaseManager::class)->connection('p71_migrator')->transaction(static function (PostgresConnection $owner) use ($account, $company, $pool): void {
            $owner->statement('SET LOCAL ROLE cp_owner');
            $owner->table('ai_metering.cp_ai_budget_routes')->insert([
                'account_id' => $account->externalId,
                'company_id' => $company,
                'tariffler_pool_id' => $pool->resultRef,
            ]);
        });

        return ['account' => $account->externalId, 'company' => $company, 'meter' => $meter->resultRef, 'pool' => $pool->resultRef];
    }

    private function seedRateCard(PostgresConnection $db): string
    {
        $now = CommandJournal::now($db);
        $keys = sodium_crypto_sign_keypair();
        $card = (new Ed25519SnapshotSigner())->sign(new RateCardSnapshot(
            'q16a-card',
            'central',
            'q16a-key',
            $now->modify('-1 hour'),
            $now->modify('+1 hour'),
            [new RateCardEntry('provider', 'model', textInputMicrosPerMillion: 1_000_000, textOutputMicrosPerMillion: 1_000_000)],
        ), base64_encode(sodium_crypto_sign_secretkey($keys)));
        $db->transaction(static function () use ($db, $card): void {
            $db->statement('SET LOCAL ROLE cp_owner');
            $db->table('ai_metering.cllm_rate_cards')->insert([
                'provider_model_key' => 'provider:model',
                'valid_period' => '['.$card->validFrom->format('Y-m-d H:i:s.uP').','.$card->validUntil->format('Y-m-d H:i:s.uP').')',
                'input_micros_per_1m' => 1_000_000,
                'output_micros_per_1m' => 1_000_000,
                'reasoning_micros_per_1m' => 0,
                'payload_jcs' => (new JcsCanonicalizer())->canonicalize(json_encode($card->unsignedPayload(), JSON_THROW_ON_ERROR), true),
                'ed25519_sig' => bin2hex(base64_decode($card->signature, true)),
                'signing_key_id' => $card->keyId,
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
