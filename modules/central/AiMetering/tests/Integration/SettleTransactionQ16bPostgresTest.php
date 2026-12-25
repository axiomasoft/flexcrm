<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Integration;

use Closure;
use ControLLM\Catalog\Ed25519SnapshotSigner;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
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
use FlexCrm\Modules\AiMetering\Application\Actions\ReserveCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\SettleCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditSettlement;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Ports\TarifflerAuthority;
use FlexCrm\Modules\AiMetering\Application\Services\MeteringReservation;
use FlexCrm\Modules\AiMetering\Application\Services\QuoteCredits;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\ProviderReceipt;
use FlexCrm\Modules\AiMetering\Infrastructure\AiMeteringServiceProvider;
use FlexCrm\Modules\AiMetering\Infrastructure\FlexCrmAiCreditsMeterDefinition;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\PostgresMeteringLedger;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\TarifflerMeteringScope;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\TarifflerSettlementRepository;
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
use InvalidArgumentException;
use Packman\Plugins\Contracts\Contributions\Extensions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Contracts\UsageTransitionGuard;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Storage\UsageStore;
use Tariffler\Quotas\Usage\SettleUsage;

#[Group('pg-integration')]
final class SettleTransactionQ16bPostgresTest extends TestCase
{
    public function test_z11_settle_pre_commit_abort_post_commit_replay_and_rollback_check_on_pg19(): void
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

            // Verify meter version registered in Tariffler matches the registered FlexCrmAiCreditsMeterDefinition.
            $meterRow = $observer->table('entitlements.trf_meters')->where('id', $funding['meter'])->first();
            self::assertNotNull($meterRow);
            self::assertSame('1', $meterRow->version);
            self::assertSame('credit', $meterRow->unit);

            // 1. Reserve 500 credits (prompt=3 + max_output=2 -> 500 minor credits) and authorize dispatch.
            $attempt = strtoupper((string) Str::uuid7());
            $reserveInput = [
                'provider' => 'provider',
                'model' => 'model',
                'prompt_tokens' => 3,
                'max_output_tokens' => 2,
                'max_credits_per_run' => '10000',
                'attempt_key' => $attempt,
            ];
            $reserveRequest = new MeteringRequest(
                $scope,
                hash('sha256', json_encode($reserveInput, JSON_THROW_ON_ERROR)),
                WireDeadlineBudget::start(5_000),
                $reserveInput,
                'q16b-reserve-idem',
            );
            $reserved = $app->make(ReserveCreditsAction::class)->execute($reserveRequest);
            $reservationId = $reserved->data['reservation_id'];
            self::assertSame('500', (string) $observer->table('entitlements.trf_pool_balances')->value('held'));

            $dispatchInput = ['reservation_id' => $reservationId, 'attempt_key' => $attempt];
            $dispatchRequest = new MeteringRequest(
                $scope,
                hash('sha256', json_encode($dispatchInput, JSON_THROW_ON_ERROR)),
                WireDeadlineBudget::start(5_000),
                $dispatchInput,
                'q16b-dispatch-idem',
            );
            $dispatched = $app->make(AuthorizeDispatchAction::class)->execute($dispatchRequest);
            self::assertTrue($dispatched->data['dispatch_authorized']);
            $fence = (int) $dispatched->data['dispatch_fence'];
            self::assertSame('dispatching', $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state'));

            $movementsBeforeSettle = $observer->table('entitlements.trf_movements')->count();

            // 2. Prepare final provider receipt for 400 credits (prompt=2 + completion=2, releasing 100 unused).
            $receiptPayload = (object) [
                'physical_call_id' => 'call-q16b-p1',
                'dispatch_fence' => $fence,
                'prompt_tokens' => 2,
                'completion_tokens' => 2,
                'reasoning_tokens' => 0,
            ];
            $receiptDigest = hash('sha256', (new JcsCanonicalizer())->canonicalize(json_encode($receiptPayload, JSON_THROW_ON_ERROR), true));
            $settleInput = [
                'reservation_id' => $reservationId,
                'attempt_key' => $attempt,
                'dispatch_fence' => $fence,
                'receipt_sha256' => $receiptDigest,
                'receipt' => $receiptPayload,
            ];
            $settleRequest = new MeteringRequest(
                $scope,
                hash('sha256', json_encode($settleInput, JSON_THROW_ON_ERROR)),
                WireDeadlineBudget::start(5_000),
                $settleInput,
                'q16b-settle-idem',
            );

            $realLedger = $app->make(PostgresMeteringLedger::class);
            $abortOnce = true;
            $observedUncommitted = false;

            $interceptedLedger = new class($realLedger, $control, $observer, $reservationId, $movementsBeforeSettle, $abortOnce, $observedUncommitted) implements MeteringLedger {
                public function __construct(
                    private readonly PostgresMeteringLedger $inner,
                    private readonly PostgresConnection $control,
                    private readonly PostgresConnection $observer,
                    private readonly string $reservationId,
                    private readonly int $movementsBeforeSettle,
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
                    if ($state === 'settled' && $this->abortOnce) {
                        $this->abortOnce = false;
                        // Inside open client tx AFTER Tariffler settle: visible on $control, invisible on $observer.
                        TestCase::assertSame('settled', $this->control->table('entitlements.trf_reservations')->where('id', $this->reservationId)->value('state'));
                        TestCase::assertSame(1, $this->control->table('entitlements.trf_usage_revisions')->count());
                        TestCase::assertSame(1, $this->control->table('entitlements.trf_usage_allocations')->count());
                        TestCase::assertGreaterThan($this->movementsBeforeSettle, $this->control->table('entitlements.trf_movements')->count());
                        TestCase::assertSame(1, $this->control->table('entitlements.trf_commands')->where('command_kind', SettleUsage::SETTLE)->count());

                        TestCase::assertSame('dispatching', $this->observer->table('entitlements.trf_reservations')->where('id', $this->reservationId)->value('state'));
                        TestCase::assertSame('500', (string) $this->observer->table('entitlements.trf_pool_balances')->value('held'));
                        TestCase::assertSame('0', (string) $this->observer->table('entitlements.trf_pool_balances')->value('used'));
                        TestCase::assertSame(0, $this->observer->table('entitlements.trf_usage_revisions')->count());
                        TestCase::assertSame(0, $this->observer->table('entitlements.trf_usage_allocations')->count());
                        TestCase::assertSame($this->movementsBeforeSettle, $this->observer->table('entitlements.trf_movements')->count());
                        TestCase::assertSame(0, $this->observer->table('entitlements.trf_outbox')->count());
                        TestCase::assertSame(0, $this->observer->table('entitlements.trf_commands')->where('command_kind', SettleUsage::SETTLE)->count());
                        TestCase::assertSame('settle_pending', $this->observer->table('ai_metering.cllm_metering_records')->where('id', $record->id)->value('state'));
                        $this->observedUncommitted = true;

                        throw new RuntimeException('Z11 simulated crash after Tariffler settle before commit.');
                    }

                    $this->inner->update($record, $state, $fields);
                }
            };

            $settleAction = new SettleCreditsAction(
                $interceptedLedger,
                new MeteringReservation($interceptedLedger),
                $app->make(CreditReservations::class),
                $app->make(CreditSettlement::class),
                $app->make(QuoteCredits::class),
            );

            // 3. Z11 pre-commit abort: rollback leaves reservation unsettled, 0 revisions, 0 new movements, 0 stream/outbox entries.
            try {
                $settleAction->execute($settleRequest, overdraft: false);
                self::fail('Expected Z11 pre-commit abort.');
            } catch (RuntimeException $e) {
                self::assertSame('Z11 simulated crash after Tariffler settle before commit.', $e->getMessage());
            }
            self::assertTrue($observedUncommitted);
            self::assertSame(0, $control->transactionLevel());
            self::assertSame('dispatching', $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state'));
            self::assertSame('500', (string) $observer->table('entitlements.trf_pool_balances')->value('held'));
            self::assertSame('0', (string) $observer->table('entitlements.trf_pool_balances')->value('used'));
            self::assertSame(0, $observer->table('entitlements.trf_usage_revisions')->count());
            self::assertSame(0, $observer->table('entitlements.trf_usage_allocations')->count());
            self::assertSame($movementsBeforeSettle, $observer->table('entitlements.trf_movements')->count());
            self::assertSame(0, $observer->table('entitlements.trf_outbox')->count());
            self::assertSame(0, $observer->table('entitlements.trf_commands')->where('command_kind', SettleUsage::SETTLE)->count());
            self::assertSame('settle_pending', $observer->table('ai_metering.cllm_metering_records')->value('state'));
            self::assertSame('0', (string) $observer->table('ai_metering.cllm_metering_records')->value('billable_credits_minor'));
            self::assertSame('pending', $observer->table('ai_metering.cllm_external_effect_intents')->where('effect_kind', 'capture')->value('state'));

            // 4. Retry commits atomically: 1 revision, unused 100 released, 1 stream entry in original window, 1 settle command.
            $committed = $settleAction->execute($settleRequest, overdraft: false);
            self::assertFalse($committed->replayed);
            self::assertSame('settled', $committed->data['state']);
            self::assertSame('400', $committed->data['billable_credits_minor']);
            self::assertSame($reservationId, $committed->data['reservation_id']);
            self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $committed->data['usage_digest']);

            self::assertSame('settled', $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state'));
            self::assertSame('0', (string) $observer->table('entitlements.trf_pool_balances')->value('held'));
            self::assertSame('400', (string) $observer->table('entitlements.trf_pool_balances')->value('used'));
            self::assertSame(1, $observer->table('entitlements.trf_usage_revisions')->count());
            $revisionRow = $observer->table('entitlements.trf_usage_revisions')->first();
            self::assertSame('400', (string) $revisionRow->quantity);
            self::assertSame($reservationId, $revisionRow->reservation_id);
            self::assertSame(strtolower($attempt), $revisionRow->attempt_ref);
            self::assertSame($committed->data['usage_digest'], $revisionRow->digest);
            $movementsAfterSettle = $observer->table('entitlements.trf_movements')->count();
            self::assertGreaterThan($movementsBeforeSettle, $movementsAfterSettle);
            self::assertSame(1, $observer->table('entitlements.trf_usage_allocations')->count());
            $allocationRow = $observer->table('entitlements.trf_usage_allocations')->first();
            self::assertSame('included', $allocationRow->kind);
            self::assertSame('400', (string) $allocationRow->quantity);
            // Included-only settle emits 0 paid outbox lines and records the revision in the original snapshot window.
            self::assertSame(0, $observer->table('entitlements.trf_outbox')->count());
            $snapshotObj = $app->make(UsageStore::class)->snapshotById($observer, $app['config']->get('tariffler.space_id'), $revisionRow->snapshot_id);
            self::assertSame($funding['window'], $snapshotObj->windows[0]->id ?? null);
            self::assertSame(1, $observer->table('entitlements.trf_commands')->where('command_kind', SettleUsage::SETTLE)->count());
            self::assertSame('settled', $observer->table('ai_metering.cllm_metering_records')->value('state'));
            self::assertSame('400', (string) $observer->table('ai_metering.cllm_metering_records')->value('billable_credits_minor'));
            self::assertSame('succeeded', $observer->table('ai_metering.cllm_external_effect_intents')->where('effect_kind', 'capture')->value('state'));

            // 5. Z11 lost response after commit -> replay with same key returns exact receipt, 0 duplicate effects.
            $replayed = $settleAction->execute($settleRequest, overdraft: false);
            self::assertTrue($replayed->replayed);
            self::assertEquals($committed->data, $replayed->data);
            self::assertSame(1, $observer->table('entitlements.trf_usage_revisions')->count());
            self::assertSame(1, $observer->table('entitlements.trf_usage_allocations')->count());
            self::assertSame($movementsAfterSettle, $observer->table('entitlements.trf_movements')->count());
            self::assertSame(0, $observer->table('entitlements.trf_outbox')->count());
            self::assertSame(1, $observer->table('entitlements.trf_commands')->where('command_kind', SettleUsage::SETTLE)->count());
            self::assertSame('400', (string) $observer->table('entitlements.trf_pool_balances')->value('used'));

            // 6. Rollback check (Проверка возврата): direct replay of TarifflerSettlementRepository::prepareCapture
            // in the caller's tx with the same effectKey returns the accepted receipt without a 2nd charge or new outbox row.
            $settlementRepo = $app->make(TarifflerSettlementRepository::class);
            $settledHold = $app->make(CreditReservations::class)->current($reservationId);
            $recordRow = $realLedger->record($scope, $attempt, $reservationId);
            $captureIntent = $realLedger->intent($recordRow, 'capture');
            self::assertNotNull($captureIntent);
            $directCommit = $settlementRepo->prepareCapture($scope, $settledHold, $captureIntent, false);
            $directResult = $control->transaction(static fn (): array => $directCommit());
            self::assertSame('400', $directResult['credits']);
            self::assertSame($committed->data['usage_digest'], $directResult['digest']);
            self::assertSame(1, $observer->table('entitlements.trf_usage_revisions')->count());
            self::assertSame(1, $observer->table('entitlements.trf_usage_allocations')->count());
            self::assertSame($movementsAfterSettle, $observer->table('entitlements.trf_movements')->count());
            self::assertSame(0, $observer->table('entitlements.trf_outbox')->count());
            self::assertSame($revisionRow->id, $observer->table('entitlements.trf_usage_revisions')->value('id'));
            self::assertSame('settled', $observer->table('ai_metering.cllm_metering_records')->value('state'));

            // 7. E4.1/fallback: another physical_call_id on the same attempt fails closed with conflict, 0 extra charges.
            $fallbackPayload = (object) [
                'physical_call_id' => 'call-q16b-fallback-p2',
                'dispatch_fence' => $fence,
                'prompt_tokens' => 2,
                'completion_tokens' => 2,
                'reasoning_tokens' => 0,
            ];
            $fallbackDigest = hash('sha256', (new JcsCanonicalizer())->canonicalize(json_encode($fallbackPayload, JSON_THROW_ON_ERROR), true));
            $fallbackInput = array_replace($settleInput, ['receipt_sha256' => $fallbackDigest, 'receipt' => $fallbackPayload]);
            $fallbackRequest = new MeteringRequest(
                $scope,
                hash('sha256', json_encode($fallbackInput, JSON_THROW_ON_ERROR)),
                WireDeadlineBudget::start(5_000),
                $fallbackInput,
                'q16b-settle-idem',
            );
            try {
                $settleAction->execute($fallbackRequest, overdraft: false);
                self::fail('Fallback receipt on the same attempt must fail closed with conflict.');
            } catch (DomainProblem $problem) {
                self::assertSame(AiMeteringProblems::conflict()->errorCode, $problem->errorCode);
            }
            self::assertSame(1, $observer->table('entitlements.trf_usage_revisions')->count());
            self::assertSame('400', (string) $observer->table('entitlements.trf_pool_balances')->value('used'));
        });
    }

    public function test_prepared_capture_fails_closed_outside_client_tx_and_unconfirmed_fact_rejected_on_pg19(): void
    {
        $this->withCentralPg19(function (
            Application $app,
            PostgresConnection $control,
            PostgresConnection $observer,
            MeteringScope $scope,
        ): void {
            // 1. Reserve & authorize dispatch.
            $attempt = strtoupper((string) Str::uuid7());
            $reserveInput = [
                'provider' => 'provider',
                'model' => 'model',
                'prompt_tokens' => 3,
                'max_output_tokens' => 2,
                'max_credits_per_run' => '10000',
                'attempt_key' => $attempt,
            ];
            $reserved = $app->make(ReserveCreditsAction::class)->execute(new MeteringRequest(
                $scope,
                hash('sha256', json_encode($reserveInput, JSON_THROW_ON_ERROR)),
                WireDeadlineBudget::start(5_000),
                $reserveInput,
                'q16b-neg-reserve',
            ));
            $reservationId = $reserved->data['reservation_id'];
            $dispatchInput = ['reservation_id' => $reservationId, 'attempt_key' => $attempt];
            $dispatched = $app->make(AuthorizeDispatchAction::class)->execute(new MeteringRequest(
                $scope,
                hash('sha256', json_encode($dispatchInput, JSON_THROW_ON_ERROR)),
                WireDeadlineBudget::start(5_000),
                $dispatchInput,
                'q16b-neg-dispatch',
            ));
            $fence = (int) $dispatched->data['dispatch_fence'];

            // 2. Unconfirmed receipt (mismatched digest) rejected before any settle.
            $receiptPayload = (object) [
                'physical_call_id' => 'call-neg-1',
                'dispatch_fence' => $fence,
                'prompt_tokens' => 2,
                'completion_tokens' => 2,
                'reasoning_tokens' => 0,
            ];
            $badDigestInput = [
                'reservation_id' => $reservationId,
                'attempt_key' => $attempt,
                'dispatch_fence' => $fence,
                'receipt_sha256' => str_repeat('0', 64),
                'receipt' => $receiptPayload,
            ];
            try {
                $app->make(SettleCreditsAction::class)->execute(new MeteringRequest(
                    $scope,
                    hash('sha256', json_encode($badDigestInput, JSON_THROW_ON_ERROR)),
                    WireDeadlineBudget::start(5_000),
                    $badDigestInput,
                    'q16b-neg-bad-digest',
                ), overdraft: false);
                self::fail('Unconfirmed receipt digest must be rejected.');
            } catch (InvalidArgumentException) {
                // Expected.
            }
            self::assertSame(0, $observer->table('entitlements.trf_usage_revisions')->count());

            // 3. Non-final UsageFact (final: false) rejected fail-closed by Tariffler SettleUsage.
            $hold = $app->make(CreditReservations::class)->current($reservationId);
            $usageStore = $app->make(UsageStore::class);
            $snapshot = $usageStore->snapshot($control, $hold);
            $scopes = $app->make(TarifflerMeteringScope::class);
            $query = $scopes->query($scope);
            $start = new DateTimeImmutable($snapshot->effective_at);
            foreach ($snapshot->windows as $window) {
                $start = max($start, new DateTimeImmutable($window->starts_at));
            }
            $nonFinalFact = new UsageFact(
                source: $scopes->source($scope),
                factId: 'ai-metering/'.$hold->id,
                attempt: $hold->dispatch_attempt,
                meter: $snapshot->meter->id,
                unit: 'credit',
                quantity: '400',
                from: $start,
                until: $start->modify('+1 microsecond'),
                evidence: new Ref('flexcrm', 'ai_usage_receipt', str_repeat('1', 64)),
                breakdown: ['prompt_tokens' => 2, 'completion_tokens' => 2],
                workRef: $hold->work_ref,
                revision: 1,
                snapshotId: $snapshot->id,
                final: false,
            );
            $settleUsage = $app->make(SettleUsage::class);
            $nonFinalId = CommandIdentity::fromPayload(
                $query->space,
                $nonFinalFact->source,
                SettleUsage::SETTLE,
                $scope->effectKey($attempt, 'capture-non-final'),
                SettleUsage::settleInput($query, $hold->id, $nonFinalFact),
            );
            $nonFinalPrepared = $app->make(TarifflerAuthority::class)->runCommand(
                $scope,
                $nonFinalId,
                fn (CommandIdentity $id) => $settleUsage->prepareCommit($id, $query, $hold->id, $nonFinalFact),
            );
            $nonFinalResult = $control->transaction(static fn () => $settleUsage->executePreparedCommit($control, $nonFinalPrepared));
            self::assertSame(CommandResultCode::Rejected, $nonFinalResult->command->resultCode);
            self::assertSame(0, $observer->table('entitlements.trf_usage_revisions')->count());
            self::assertSame('dispatching', $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state'));

            // 4. Calling TarifflerSettlementRepository::prepareCapture closure outside an open client tx fails closed.
            $validDigest = hash('sha256', (new JcsCanonicalizer())->canonicalize(json_encode($receiptPayload, JSON_THROW_ON_ERROR), true));
            $fakeIntent = (object) [
                'external_effect_key' => $scope->effectKey($attempt, 'capture-no-tx'),
                'pending_credits_minor' => '400',
                'request' => [
                    'receipt_sha256' => $validDigest,
                    'breakdown' => ['prompt_tokens' => 2, 'completion_tokens' => 2, 'reasoning_tokens' => 0],
                ],
            ];
            $commitClosure = $app->make(TarifflerSettlementRepository::class)->prepareCapture($scope, $hold, $fakeIntent, false);
            try {
                $commitClosure();
                self::fail('Prepared capture executed outside an open client transaction.');
            } catch (DomainProblem $problem) {
                self::assertSame(AiMeteringProblems::unavailable()->errorCode, $problem->errorCode);
            }
            self::assertSame(0, $observer->table('entitlements.trf_usage_revisions')->count());
            self::assertSame(0, $observer->table('entitlements.trf_outbox')->count());
            self::assertSame('dispatching', $observer->table('entitlements.trf_reservations')->where('id', $reservationId)->value('state'));
            self::assertSame('500', (string) $observer->table('entitlements.trf_pool_balances')->value('held'));
        });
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
                'controllm.rate_card_keys' => ['q16b-key' => $key],
                'controllm.model_limits' => ['provider:model' => ['max_context_tokens' => 20, 'hard_max_output_tokens' => 10]],
                'controllm.credits_per_usd' => '100',
            ]);

            $scope = new MeteringScope($funding['account'], $funding['company'], 'q16b');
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
        $evidence = new Ref('flexcrm', 'evidence', 'q16b-test');
        $basis = new Ref('flexcrm', 'billing_basis', 'q16b-included');
        $from = CommandJournal::now($db)->modify('-1 hour');
        $proof = static function (string $action, string $resource, string $key, array $input) use ($service, $space): AdminProof {
            $digest = AdminProof::digest($service, $service, $space, $action, $resource, $key, 0, $input);

            return new AdminProof($service, $service, $space, $action, $resource, $key, $digest, new DateTimeImmutable('+2 minutes'));
        };

        $assignment = $app->make(AssignPlan::class)->assign(
            $space, 'base:plan', $versions['solo'], $account, $from, null, 0, 'q16b-plan',
            $proof(AssignPlan::ACTION, 'base:plan', 'q16b-plan', AssignPlan::input($versions['solo'], $account, $from, null, $evidence,
                slot: 'base:plan', fundingMode: FundingMode::Direct, includedBasis: $basis)),
            $evidence, slot: 'base:plan', fundingMode: FundingMode::Direct, includedBasis: $basis,
        );
        self::assertNull($assignment->rejection);
        self::assertNotNull($assignment->resultRef);

        $funding = $app->make(ConfigureFunding::class);
        $definition = $app->make(Extensions::class)->handler(MeterDefinition::class, 'ai.credits');
        self::assertInstanceOf(FlexCrmAiCreditsMeterDefinition::class, $definition);
        $input = ConfigureFunding::meterInput('1', $definition);
        $meter = $funding->registerMeter($proof(ConfigureFunding::REGISTER_METER, 'ai.credits', 'q16b-meter', $input), '1', $definition);
        self::assertSame(CommandResultCode::Succeeded, $meter->resultCode);

        $args = [$account, $meter->resultRef, PoolMode::FiniteGrants, new FundingCalendar(new Ref('flexcrm', 'calendar', 'q16b-utc'), '1', 'UTC')];
        $pool = $funding->registerPool($proof(ConfigureFunding::REGISTER_POOL, 'q16b-pool', 'q16b-pool', ConfigureFunding::poolInput(...$args)), ...$args);
        self::assertSame(CommandResultCode::Succeeded, $pool->resultCode);

        $issue = ['initial', $account, '1', '100000', $from, null, $evidence];
        $grant = $app->make(GrantLedger::class)->issueGrant(
            $proof(GrantLedger::ISSUE_GRANT, $pool->resultRef, 'q16b-issue', GrantLedger::issueInput(...$issue)), ...$issue,
        );
        self::assertSame(CommandResultCode::Succeeded, $grant->resultCode);

        $args = [$assignment->resultRef, $basis, 'direct', $account, $meter->resultRef, $pool->resultRef, $from];
        $binding = $funding->bindPool($proof(ConfigureFunding::BIND_POOL, 'q16b-binding', 'q16b-bind', ConfigureFunding::bindingInput(...$args)), 0, ...$args);
        self::assertSame(CommandResultCode::Succeeded, $binding->resultCode);

        $windowId = (string) Str::uuid7();
        $db->table('entitlements.trf_stream_windows')->insert([
            'space_id' => $space,
            'id' => $windowId,
            'export_partition' => 'q16b',
            'period_ref' => 'q16b-month',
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
            'slug' => 'q16b-test',
            'signup_key' => 'q16b-test',
            'tenant_resource_ref' => 'q16b-test',
            'owner_identity_id' => (string) Str::uuid7(),
            'org_mode' => 'single',
            'base_plan_version' => $versions['solo'],
            'status' => 'active',
        ]);
        $db->table('provisioning.cp_control_routes')->insert([
            'account_id' => $account->externalId,
            'cluster_id' => (string) Str::uuid7(),
            'database_name' => 'acc_'.bin2hex(random_bytes(8)),
            'incarnation' => 'q16b',
            'route_revision' => '1',
            'recovery_generation' => bin2hex(random_bytes(16)),
            'route_state' => 'active',
            'pooler_dsn_ref' => 'q16b-test',
            'direct_dsn_ref' => 'q16b-test',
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
            'q16b-card',
            'central',
            'q16b-key',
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
