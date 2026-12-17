<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Integration;

use Closure;
use ControLLM\Catalog\Ed25519SnapshotSigner;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AiMetering\Application\Actions\AuthorizeDispatchAction;
use FlexCrm\Modules\AiMetering\Application\Actions\PreviewBudgetAction;
use FlexCrm\Modules\AiMetering\Application\Actions\RefundCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReleaseCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\RenewReservationAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReserveCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\SettleCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\SweepReservationsAction;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditSettlement;
use FlexCrm\Modules\AiMetering\Application\Ports\TarifflerAuthority;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringResult;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Infrastructure\FlexCrmAiCreditsMeterDefinition;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\MeteringDatabase;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\PostgresMeteringLedger;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\TarifflerCreditsRepository;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\TarifflerMeteringScope;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Str;
use Packman\Plugins\Contracts\Contributions\Extensions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Storage\UsageStore;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ReserveUsage;

#[Group('pg-integration')]
final class AiMeteringConcurrentReserveTest extends TestCase
{
    public function test_ledger_reads_the_control_transaction_and_rejects_untrusted_sessions(): void
    {
        require_once __DIR__.'/AiMeteringPostgresFixture.php';
        $fixture = new AiMeteringPostgresFixture();
        try {
            [$app, $legacy] = $fixture->boot();
            $database = $app->make(MeteringDatabase::class);
            $this->assertUnavailable(fn () => $database->connection());
            $control = $fixture->useWorkerConnection($app);
            $ledger = $app->make(PostgresMeteringLedger::class);
            $scope = new MeteringScope((string) Str::uuid7(), (string) Str::uuid7(), 'p71');
            $read = fn () => $ledger->record($scope, 'p71-uncommitted');
            self::assertSame($control, $database->connection());
            self::assertNotSame($legacy, $control);
            $control->beginTransaction();
            try {
                $row = $ledger->start($scope, 'p71-uncommitted');
                self::assertSame($row->id, $read()?->id);
                self::assertFalse($legacy->table('ai_metering.cllm_metering_records')->where('id', $row->id)->exists());
                $control->statement('SET LOCAL search_path TO entitlements, ai_metering, pg_temp');
                $this->assertUnavailable($read);
            } finally {
                $control->rollBack();
            }
            self::assertNull($read());

            $direct = $app['db']->connection('control_plane::direct');
            $migrator = $app['db']->connection('p71_migrator');
            foreach ([$control, $direct] as $connection) {
                $pdo = $connection->getPdo();
                $pdo->beginTransaction();
                try {
                    $this->assertUnavailable($read);
                } finally {
                    $pdo->rollBack();
                }
                $connection->setPdo($migrator->getPdo());
                try {
                    $read();
                    self::fail('Metering accepted a substituted migrator session.');
                } catch (RuntimeException $error) {
                    self::assertSame('PostgreSQL database or login privileges do not match the configured identity.', $error->getMessage());
                } finally {
                    $connection->setPdo($pdo);
                }
            }

            $directPdo = $direct->getPdo();
            $direct->setPdo($control->getPdo());
            try {
                $this->assertUnavailable($read);
            } finally {
                $direct->setPdo($directPdo);
            }

            $app['config']->set('tariffler.connection', 'central');
            $this->assertUnavailable($read);
            $app['config']->set('tariffler.connection', 'control_plane');
            self::assertNull($read());

            $migrator->transaction(static function () use ($migrator): void {
                $migrator->statement('SET LOCAL ROLE cp_owner');
                $migrator->statement('CREATE TABLE public.tenant_binding (id uuid PRIMARY KEY)');
            });
            $this->assertUnavailable($read);
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    private function assertUnavailable(Closure $operation): void
    {
        try {
            $operation();
            self::fail('Metering accepted an untrusted control connection.');
        } catch (DomainProblem $error) {
            self::assertSame(AiMeteringProblems::unavailable()->errorCode, $error->errorCode);
        }
    }

    public function test_metering_proof_is_bound_to_the_exact_command_input(): void
    {
        require_once __DIR__.'/AiMeteringPostgresFixture.php';
        $fixture = new AiMeteringPostgresFixture();
        try {
            [$app] = $fixture->boot();
            $db = $fixture->useWorkerConnection($app);
            $funding = $this->seedFunding($app, $db);
            $scope = new MeteringScope($funding['account'], $funding['company'], 'p71');
            $scopes = $app->make(TarifflerMeteringScope::class);
            $query = $scopes->query($scope);
            $source = $scopes->source($scope);
            $authority = $app->make(TarifflerAuthority::class);
            $usage = $app->make(UsageStore::class);
            $key = $scope->effectKey('p71-proof', 'reserve');
            $reserve = fn (string $maximum) => CommandIdentity::fromPayload(
                $query->space, $source, ReserveUsage::ACTION, $key, ReserveUsage::input($query, $funding['meter'], $maximum),
            );
            $command = $reserve('200');
            $verify = fn () => $app->make(AuthorityVerifier::class)->verify($query, $command->kind, $command->operationKey);
            $proof = $authority->runCommand($scope, $command, static function (CommandIdentity $bound) use ($command, $verify) {
                self::assertSame($command, $bound);

                return $verify();
            });
            self::assertCount(1, $proof->evidences);
            self::assertSame($command->inputDigest, $proof->evidences[0]->digest);
            self::assertNull($usage->checkProof($db, $command, $query, $proof));
            self::assertNotNull($usage->checkProof($db, $reserve('201'), $query, $proof));
            $other = new CommandIdentity($query->space, $source, $command->kind, hash('sha256', 'other'), $command->inputDigest);
            self::assertNotNull($usage->checkProof($db, $other, $query, $proof));
            self::assertSame([], $verify()->evidences);

            $deny = static fn () => self::fail('An invalid scope received a verified command grant.');
            $otherScope = new MeteringScope($scope->account, (string) Str::uuid7(), $scope->incarnation);
            $otherSpace = new Ref('tariffler', 'space', (string) Str::uuid7());
            foreach ([
                [$scope, new CommandIdentity($otherSpace, $source, $command->kind, $key, $command->inputDigest)],
                [$scope, new CommandIdentity($query->space, $scopes->source($otherScope), $command->kind, $key, $command->inputDigest)],
                [$otherScope, $command],
                [new MeteringScope($scope->account, $scope->company, 'other'), $command],
                [new MeteringScope($scope->account, 'bad-company', 'p71'), $command],
            ] as [$candidate, $identity]) {
                try {
                    $authority->runCommand($candidate, $identity, $deny);
                    self::fail('An unrelated metering authority was accepted.');
                } catch (DomainProblem $failure) {
                    self::assertSame(AiMeteringProblems::invalidTenantBinding()->errorCode, $failure->errorCode);
                }
            }
            $unknown = new CommandIdentity($query->space, $source, 'unexpected', $key, $command->inputDigest);
            $badKey = new CommandIdentity($query->space, $source, $command->kind, 'not-a-digest', $command->inputDigest);
            $this->assertUnavailable(fn () => $authority->runCommand($scope, $unknown, $deny));
            $this->assertUnavailable(fn () => $authority->runCommand($scope, $badKey, $deny));
            $this->assertUnavailable(fn () => $authority->runRead($scope, ReserveUsage::ACTION, $deny));
            foreach ([DecideAccess::ACTION, ReadUsage::REMAINING] as $action) {
                $read = $authority->runRead($scope, $action, fn () => $app->make(AuthorityVerifier::class)->verify($query, $action));
                self::assertCount(1, $read->evidences);
                self::assertNull($read->operationKey);
                self::assertSame(hash('sha256', hash('sha256', $scope->account."\n".$action)."\n".$action), $read->evidences[0]->digest);
            }

            try {
                $db->transaction(fn () => $authority->runCommand($scope, $command, $deny));
                self::fail('A command was prepared inside a transaction.');
            } catch (DomainProblem $failure) {
                self::assertSame(AiMeteringProblems::wireInsideTransaction()->errorCode, $failure->errorCode);
            }
            $interrupted = new RuntimeException('Interrupt the command after authorization.');
            try {
                $authority->runCommand($scope, $command, static fn () => throw $interrupted);
                self::fail('An interrupted grant was not propagated.');
            } catch (RuntimeException $failure) {
                self::assertSame($interrupted, $failure);
            }
            self::assertSame([], $verify()->evidences);

            $heads = $app['db']->connection('p71_maintenance')->table('entitlements.trf_authority_heads');
            foreach (['blocked', 'stream_gap'] as $column) {
                self::assertSame(1, (clone $heads)->where('head_kind', 'stream')->update([$column => true]));
                try {
                    $authority->runCommand($scope, $command, $deny);
                    self::fail('A blocked or incomplete authority stream was accepted.');
                } catch (WireError $failure) {
                    self::assertSame('entitlement_unverifiable', $failure->errorCode);
                } finally {
                    (clone $heads)->where('head_kind', 'stream')->update([$column => false]);
                }
                self::assertSame([], $verify()->evidences);
            }
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    public function test_preview_and_replayed_reserve_preserve_the_company_and_hold(): void
    {
        $this->withFundedReservation(function (Application $app, PostgresConnection $db, MeteringScope $scope, array $binding, MeteringResult $held): void {
            $input = $this->reserveInput($binding['attempt_key']);
            $preview = $app->make(PreviewBudgetAction::class)->execute($this->request($scope, 'preview', $input));
            self::assertSame('200', $preview->data['reserved_credits_minor']);

            $reserve = $app->make(ReserveCreditsAction::class);
            $foreign = new MeteringScope($scope->account, (string) Str::uuid7(), $scope->incarnation);
            try {
                $reserve->execute($this->request($foreign, 'reserve', $input));
                self::fail('A different company reused the original route.');
            } catch (DomainProblem $failure) {
                self::assertSame(AiMeteringProblems::exhausted()->errorCode, $failure->errorCode);
            }
            $replayed = $reserve->execute($this->request($scope, 'reserve', $input));
            self::assertTrue($replayed->replayed);
            self::assertEquals($held->data, $replayed->data);
            self::assertSame(1, $db->table('entitlements.trf_reservations')->count());
            self::assertSame('200', (string) $db->table('entitlements.trf_pool_balances')->value('held'));
            self::assertSame(1, $db->table('entitlements.trf_commands')->where('command_kind', ReserveUsage::ACTION)->count());
        });
    }

    public function test_real_tariffler_dispatch_uses_the_attempt_key_and_replays(): void
    {
        $this->withFundedReservation(function (Application $app, PostgresConnection $db, MeteringScope $scope, array $binding, MeteringResult $reserve): void {
            $id = $binding['reservation_id'];
            $attempt = $binding['attempt_key'];
            $request = $this->request($scope, 'dispatch', $binding);
            $action = $app->make(AuthorizeDispatchAction::class);

            $fresh = $action->execute($request);
            self::assertTrue($fresh->data['dispatch_authorized']);
            self::assertFalse($fresh->replayed);
            self::assertSame($attempt, $fresh->data['attempt_key']);
            self::assertNotSame(strtolower($attempt), $fresh->data['external_effect_key']);
            $credits = $app->make(TarifflerCreditsRepository::class);
            $hold = $credits->current($id);
            self::assertSame(strtolower($attempt), $hold->dispatch_attempt);
            self::assertSame($fresh->data['dispatch_fence'], $hold->fence);
            self::assertFalse($credits->authorize($scope, $id, strtolower($attempt), $reserve->data['state_version'],
                $reserve->data['dispatch_fence'], $fresh->data['external_effect_key']));

            $replay = $action->execute($request);
            self::assertTrue($replay->replayed);
            self::assertEquals(array_replace($fresh->data, ['replayed' => true]), $replay->data);
            self::assertSame(1, $db->table('entitlements.trf_commands')->where('operation_key', $fresh->data['external_effect_key'])->count());
            self::assertSame(1, $db->table('ai_metering.cllm_external_effect_intents')->where('effect_kind', 'dispatch')->count());
        });
    }

    #[TestWith([false, 'release_reservation'])]
    #[TestWith([true, 'release_no_effect'])]
    public function test_release_replays_without_a_second_effect(bool $dispatched, string $kind): void
    {
        $this->withFundedReservation(function (Application $app, PostgresConnection $db, MeteringScope $scope, array $binding) use ($dispatched, $kind): void {
            if ($dispatched) {
                $dispatch = $app->make(AuthorizeDispatchAction::class)->execute($this->request($scope, 'dispatch', $binding));
                self::assertTrue($dispatch->data['dispatch_authorized']);
                $db->table('entitlements.trf_reservations')->where('id', $binding['reservation_id'])
                    ->update(['lease_until' => CommandJournal::now($db)->modify('-1 second')]);
                self::assertSame(1, $app->make(SweepReservationsAction::class)->execute());
                self::assertSame(1, $db->table('ai_metering.cllm_policy_accounts')->value('open_unknown_count'));
                $binding += [
                    'dispatch_fence' => $dispatch->data['dispatch_fence'],
                    'no_effect_evidence' => hash('sha256', 'p71-provider-confirmed-no-effect'),
                ];
            }
            $request = $this->request($scope, 'release', $binding);
            $action = $app->make(ReleaseCreditsAction::class);
            $released = $action->execute($request);
            self::assertSame('released', $released->data['state']);
            self::assertFalse($released->replayed);
            $replayed = $action->execute($request);
            self::assertTrue($replayed->replayed);
            self::assertEquals($released->data, $replayed->data);
            self::assertSame('0', (string) $db->table('entitlements.trf_pool_balances')->value('held'));
            self::assertSame(1, $db->table('entitlements.trf_commands')->where('command_kind', $kind)->count());
            self::assertSame(0, $db->table('ai_metering.cllm_policy_accounts')->value('open_unknown_count'));
        });
    }

    public function test_grant_funded_dispatch_rejects_overdraft_and_can_still_capture(): void
    {
        $this->withFundedReservation(function (Application $app, PostgresConnection $db, MeteringScope $scope, array $binding): void {
            $dispatch = $app->make(AuthorizeDispatchAction::class)->execute($this->request($scope, 'dispatch', $binding));
            $db->table('ai_metering.cllm_policy_accounts')->where('account_id', $scope->account)->update(['overdraft_enabled' => true]);

            $action = $app->make(SettleCreditsAction::class);
            try {
                $action->execute($this->settlementRequest($scope, $dispatch, true), overdraft: true);
                self::fail('The grant-funded hold accepted overdraft.');
            } catch (DomainProblem $problem) {
                self::assertSame(402, $problem->httpStatus());
            }
            self::assertSame(0, $db->table('ai_metering.cllm_usage_receipts')->count());
            self::assertSame('dispatching', $db->table('ai_metering.cllm_metering_records')->value('state'));
            self::assertSame(0, $db->table('ai_metering.cllm_external_effect_intents')->where('effect_kind', 'overdraft')->count());

            $captured = $action->execute($this->settlementRequest($scope, $dispatch, false), overdraft: false);
            self::assertSame('settled', $captured->data['state']);
            self::assertSame('200', $captured->data['billable_credits_minor']);

            $correction = $this->settlementRequest($scope, $dispatch, false, completion: 0);
            $request = $this->request($scope, 'refund', $correction->input + ['predecessor_digest' => $captured->data['usage_digest']]);
            $refund = $app->make(RefundCreditsAction::class);
            $corrected = $refund->execute($request);
            self::assertSame('100', $corrected->data['billable_credits_minor']);
            self::assertNotSame($captured->data['usage_digest'], $corrected->data['usage_digest']);
            self::assertTrue($refund->execute($request)->replayed);
            self::assertSame(2, $db->table('entitlements.trf_usage_revisions')->count());
            self::assertSame('100', (string) $db->table('entitlements.trf_pool_balances')->value('used'));
        });
    }

    #[TestWith([false, 'settle_pending', 'capture'])]
    #[TestWith([true, 'overdraft_pending', 'overdraft'])]
    public function test_sweep_escalates_expired_dispatch_after_receipt_persistence(bool $overdraft, string $pending, string $kind): void
    {
        $this->withFundedReservation(function (Application $app, PostgresConnection $db, MeteringScope $scope, array $binding) use ($overdraft, $pending, $kind): void {
            $dispatch = $app->make(AuthorizeDispatchAction::class)->execute($this->request($scope, 'dispatch', $binding));
            $db->table('ai_metering.cllm_policy_accounts')->where('account_id', $scope->account)->update(['overdraft_enabled' => true]);
            $request = $this->settlementRequest($scope, $dispatch, $overdraft);

            $crash = AiMeteringProblems::unavailable();
            $settlement = $this->createMock(CreditSettlement::class);
            $settlement->expects($this->exactly((int) $overdraft))->method('assertOverdraftEligible');
            $settlement->expects($this->once())->method('prepareCapture')->willThrowException($crash);
            $app->instance(CreditSettlement::class, $settlement);
            try {
                $app->make(SettleCreditsAction::class)->execute($request, $overdraft);
                self::fail('Settlement continued past the simulated crash.');
            } catch (DomainProblem $problem) {
                self::assertSame($crash, $problem);
            }
            self::assertSame($request->input['receipt_sha256'], $db->table('ai_metering.cllm_usage_receipts')->value('receipt_sha256'));
            self::assertSame($pending, $db->table('ai_metering.cllm_metering_records')->value('state'));

            $held = $db->table('entitlements.trf_pool_balances')->value('held');
            $reservations = $db->table('entitlements.trf_reservations')->where('id', $binding['reservation_id']);
            self::assertSame('dispatching', $reservations->value('state'));
            self::assertSame(1, (clone $reservations)->update(['lease_until' => CommandJournal::now($db)->modify('-1 second')]));
            $sweep = $app->make(SweepReservationsAction::class);
            self::assertSame(1, $sweep->execute());
            self::assertSame('pending_reconciliation', $reservations->value('state'));
            self::assertSame($held, $db->table('entitlements.trf_pool_balances')->value('held'));
            self::assertSame($pending, $db->table('ai_metering.cllm_metering_records')->value('state'));
            self::assertSame('pending', $db->table('ai_metering.cllm_external_effect_intents')->where('effect_kind', $kind)->value('state'));
            self::assertSame(0, $sweep->execute());
        });
    }

    public function test_renewal_replays_its_original_result_after_a_later_renewal(): void
    {
        $this->withFundedReservation(function (Application $app, PostgresConnection $db, MeteringScope $scope, array $binding): void {
            $hold = $app->make(TarifflerCreditsRepository::class)->current($binding['reservation_id']);
            $lease = new DateTimeImmutable($hold->lease_until);
            $a = $this->request($scope, 'renew-a', $binding + ['lease_until' => $lease->modify('+1 second')->format(DATE_RFC3339_EXTENDED)]);
            $b = $this->request($scope, 'renew-b', $binding + ['lease_until' => $lease->modify('+2 seconds')->format(DATE_RFC3339_EXTENDED)]);
            $action = $app->make(RenewReservationAction::class);
            $first = $action->execute($a);
            $second = $action->execute($b);
            self::assertTrue($first->data['accepted']);
            self::assertFalse($first->replayed);
            self::assertTrue($second->data['accepted']);
            self::assertGreaterThan($first->data['state_version'], $second->data['state_version']);

            $replay = $action->execute($a);
            self::assertTrue($replay->replayed);
            self::assertEquals($first->data, $replay->data);

            $this->expectException(DomainProblem::class);
            $this->expectExceptionMessage(AiMeteringProblems::conflict()->getMessage());
            $action->execute($this->request($scope, 'renew-a', $b->input));
        });
    }

    public function test_twenty_independent_runtime_sessions_reserve_without_a_deadlock(): void
    {
        require_once __DIR__.'/AiMeteringPostgresFixture.php';
        $fixture = new AiMeteringPostgresFixture();
        try {
            [$app] = $fixture->boot();
            $db = $fixture->useWorkerConnection($app);
            $funding = $this->seedFunding($app, $db);
            $key = $this->seedRateCard($app['db']->connection('p71_migrator'));
            $workers = [];
            try {
                for ($number = 0; $number < 20; $number++) {
                    $process = proc_open([PHP_BINARY, __DIR__.'/reserve-worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                    self::assertIsResource($process);
                    $workers[] = [$process, $pipes];
                }
                foreach ($workers as $number => [$process, $pipes]) {
                    fwrite($pipes[0], json_encode([
                        'database' => $db->getDatabaseName(), 'account' => $funding['account'], 'company' => $funding['company'],
                        'meter' => $funding['meter'], 'rate_card_key' => $key, 'attempt' => 'p71-concurrent-'.$number,
                    ], JSON_THROW_ON_ERROR));
                    fclose($pipes[0]);
                }
                $reservations = $sessionIds = [];
                foreach ($workers as [$process, $pipes]) {
                    stream_set_timeout($pipes[1], 45);
                    $output = stream_get_contents($pipes[1]);
                    $error = stream_get_contents($pipes[2]);
                    $result = json_decode($output, true);
                    self::assertIsArray($result, $error);
                    self::assertArrayNotHasKey('failure', $result, $output);
                    $sessionIds[] = $result['pid'];
                    $reservations[] = $result['reservation_id'];
                }
            } finally {
                foreach ($workers as [$process, $pipes]) {
                    foreach ($pipes as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                    proc_close($process);
                }
            }
            self::assertCount(20, array_unique($sessionIds));
            self::assertCount(20, array_unique($reservations));
            self::assertSame(20, $db->table('ai_metering.cllm_metering_records')->where('state', 'reserved')->count());
            self::assertSame('4000', (string) $db->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    /** @return array{account: string, company: string, meter: string, pool: string} */
    private function seedFunding(Application $app, PostgresConnection $db): array
    {
        $versions = $app->make(TariffCatalogSeeder::class)->seed();
        $space = $app['config']->get('tariffler.space_id');
        $account = new Ref('flexcrm', 'account', (string) Str::uuid7());
        $company = (string) Str::uuid7();
        $service = new Ref('flexcrm', 'service', 'provisioning');
        $evidence = new Ref('flexcrm', 'evidence', 'p71-concurrency');
        $basis = new Ref('flexcrm', 'billing_basis', 'p71-included');
        $from = CommandJournal::now($db)->modify('-1 hour');
        $proof = static function (string $action, string $resource, string $key, array $input) use ($service, $space): AdminProof {
            $digest = AdminProof::digest($service, $service, $space, $action, $resource, $key, 0, $input);

            return new AdminProof($service, $service, $space, $action, $resource, $key, $digest, new DateTimeImmutable('+2 minutes'));
        };
        $assignment = $app->make(AssignPlan::class)->assign(
            $space, 'base:plan', $versions['solo'], $account, $from, null, 0, 'p71-plan',
            $proof(AssignPlan::ACTION, 'base:plan', 'p71-plan', AssignPlan::input($versions['solo'], $account, $from, null, $evidence,
                slot: 'base:plan', fundingMode: FundingMode::Direct, includedBasis: $basis)),
            $evidence, slot: 'base:plan', fundingMode: FundingMode::Direct, includedBasis: $basis,
        );
        self::assertNull($assignment->rejection);
        self::assertNotNull($assignment->resultRef);

        $funding = $app->make(ConfigureFunding::class);
        $definition = $app->make(Extensions::class)->handler(MeterDefinition::class, 'ai.credits');
        self::assertInstanceOf(FlexCrmAiCreditsMeterDefinition::class, $definition);
        $input = ConfigureFunding::meterInput('1', $definition);
        self::assertSame([
            'version' => '1', 'unit' => 'credit', 'scale' => 0, 'aggregation' => 'additive',
            'dimension_schema' => '{}', 'handler_id' => 'ai_credits', 'handler_version' => '1.0',
        ], $input);
        $meter = $funding->registerMeter(
            $proof(ConfigureFunding::REGISTER_METER, 'ai.credits', 'p71-meter', $input),
            '1', $definition,
        );
        self::assertSame(CommandResultCode::Succeeded, $meter->resultCode);
        $args = [$account, $meter->resultRef, PoolMode::FiniteGrants, new FundingCalendar(new Ref('flexcrm', 'calendar', 'p71-utc'), '1', 'UTC')];
        $pool = $funding->registerPool($proof(ConfigureFunding::REGISTER_POOL, 'p71-pool', 'p71-pool', ConfigureFunding::poolInput(...$args)), ...$args);
        self::assertSame(CommandResultCode::Succeeded, $pool->resultCode);
        $issue = ['initial', $account, '1', '100000', $from, null, $evidence];
        $grant = $app->make(GrantLedger::class)->issueGrant(
            $proof(GrantLedger::ISSUE_GRANT, $pool->resultRef, 'p71-issue', GrantLedger::issueInput(...$issue)), ...$issue,
        );
        self::assertSame(CommandResultCode::Succeeded, $grant->resultCode);
        $args = [$assignment->resultRef, $basis, 'direct', $account, $meter->resultRef, $pool->resultRef, $from];
        $binding = $funding->bindPool($proof(ConfigureFunding::BIND_POOL, 'p71-binding', 'p71-bind', ConfigureFunding::bindingInput(...$args)), 0, ...$args);
        self::assertSame(CommandResultCode::Succeeded, $binding->resultCode);
        $db->table('entitlements.trf_stream_windows')->insert([
            'space_id' => $space, 'id' => (string) Str::uuid7(), 'export_partition' => 'p71',
            'period_ref' => 'p71-month', 'starts_at' => $from, 'ends_at' => $from->modify('+1 day'),
            'basis_refs' => CanonicalJson::encode([$basis]),
        ]);
        $head = [
            'space_id' => $space, 'authority_ref' => (new Ref('flexcrm', 'authority', 'global_identity'))->key(),
            'stream_scope_ref' => $account->key(), 'epoch' => 1, 'observed_through' => 1,
            'stream_gap' => false, 'blocked' => false, 'proof_policy_version' => '1',
        ];
        $app['db']->connection('p71_maintenance')->table('entitlements.trf_authority_heads')->insert([
            $head + ['head_kind' => 'stream', 'scope_key' => '*'],
            $head + ['head_kind' => 'subject', 'scope_key' => $service->key()],
        ]);
        $db->table('provisioning.cp_accounts')->insert([
            'id' => $account->externalId, 'slug' => 'p71-test', 'signup_key' => 'p71-test', 'tenant_resource_ref' => 'p71-test',
            'owner_identity_id' => (string) Str::uuid7(), 'org_mode' => 'single', 'base_plan_version' => $versions['solo'], 'status' => 'active',
        ]);
        $db->table('provisioning.cp_control_routes')->insert([
            'account_id' => $account->externalId, 'cluster_id' => (string) Str::uuid7(), 'database_name' => 'acc_'.bin2hex(random_bytes(8)),
            'incarnation' => 'p71', 'route_revision' => '1', 'recovery_generation' => bin2hex(random_bytes(16)), 'route_state' => 'active',
            'pooler_dsn_ref' => 'p71-test', 'direct_dsn_ref' => 'p71-test',
        ]);
        $app['db']->connection('p71_migrator')->transaction(function (PostgresConnection $owner) use ($account, $company, $pool): void {
            $owner->statement('SET LOCAL ROLE cp_owner');
            $owner->table('ai_metering.cp_ai_budget_routes')->insert([
                'account_id' => $account->externalId, 'company_id' => $company, 'tariffler_pool_id' => $pool->resultRef,
            ]);
        });

        return ['account' => $account->externalId, 'company' => $company, 'meter' => $meter->resultRef, 'pool' => $pool->resultRef];
    }

    private function seedRateCard(PostgresConnection $db): string
    {
        $now = CommandJournal::now($db);
        $keys = sodium_crypto_sign_keypair();
        $card = (new Ed25519SnapshotSigner())->sign(new RateCardSnapshot(
            'p71-card', 'central', 'p71-key', $now->modify('-1 hour'), $now->modify('+1 hour'),
            [new RateCardEntry('provider', 'model', textInputMicrosPerMillion: 1_000_000, textOutputMicrosPerMillion: 1_000_000)],
        ), base64_encode(sodium_crypto_sign_secretkey($keys)));
        $db->transaction(function () use ($db, $card): void {
            $db->statement('SET LOCAL ROLE cp_owner');
            $db->table('ai_metering.cllm_rate_cards')->insert([
                'provider_model_key' => 'provider:model',
                'valid_period' => '['.$card->validFrom->format('Y-m-d H:i:s.uP').','.$card->validUntil->format('Y-m-d H:i:s.uP').')',
                'input_micros_per_1m' => 1_000_000, 'output_micros_per_1m' => 1_000_000, 'reasoning_micros_per_1m' => 0,
                'payload_jcs' => (new JcsCanonicalizer())->canonicalize(json_encode($card->unsignedPayload(), JSON_THROW_ON_ERROR), true),
                'ed25519_sig' => bin2hex(base64_decode($card->signature, true)), 'signing_key_id' => $card->keyId,
            ]);
        });

        return base64_encode(sodium_crypto_sign_publickey($keys));
    }

    private function reserveInput(string $attempt): array
    {
        return [
            'provider' => 'provider', 'model' => 'model', 'prompt_tokens' => 1, 'max_output_tokens' => 1,
            'max_credits_per_run' => '10000', 'attempt_key' => $attempt,
        ];
    }

    private function request(MeteringScope $scope, string $key, array $input): MeteringRequest
    {
        return new MeteringRequest($scope, hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
            WireDeadlineBudget::start(5_000), $input, 'p71-'.$key);
    }

    private function settlementRequest(MeteringScope $scope, MeteringResult $dispatch, bool $overdraft, int $completion = 1): MeteringRequest
    {
        $receipt = (object) [
            'physical_call_id' => 'p71-provider-call', 'dispatch_fence' => $dispatch->data['dispatch_fence'],
            'prompt_tokens' => 1, 'completion_tokens' => $completion, 'reasoning_tokens' => 0, 'overdraft' => $overdraft,
        ];
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($receipt, JSON_THROW_ON_ERROR), true);

        return $this->request($scope, $overdraft ? 'overdraft' : 'capture', [
            'attempt_key' => $dispatch->data['attempt_key'], 'reservation_id' => $dispatch->data['reservation_id'],
            'dispatch_fence' => $receipt->dispatch_fence, 'receipt_sha256' => hash('sha256', $canonical), 'receipt' => $receipt,
        ]);
    }

    /** @param Closure(Application, PostgresConnection, MeteringScope, array{attempt_key: string, reservation_id: string}, MeteringResult): void $test */
    private function withFundedReservation(Closure $test): void
    {
        require_once __DIR__.'/AiMeteringPostgresFixture.php';
        $fixture = new AiMeteringPostgresFixture();
        try {
            [$app] = $fixture->boot();
            $db = $fixture->useWorkerConnection($app);
            $funding = $this->seedFunding($app, $db);
            $key = $this->seedRateCard($app['db']->connection('p71_migrator'));
            $app['config']->set([
                'controllm.meter_id' => $funding['meter'],
                'controllm.rate_card_keys' => ['p71-key' => $key],
                'controllm.model_limits' => ['provider:model' => ['max_context_tokens' => 20, 'hard_max_output_tokens' => 10]],
                'controllm.credits_per_usd' => '100',
            ]);
            $scope = new MeteringScope($funding['account'], $funding['company'], 'p71');
            $attempt = strtoupper((string) Str::uuid7());
            $reserve = $app->make(ReserveCreditsAction::class)->execute($this->request($scope, 'reserve', $this->reserveInput($attempt)));
            self::assertArrayHasKey('reservation_id', $reserve->data);
            $test($app, $db, $scope, ['attempt_key' => $attempt, 'reservation_id' => $reserve->data['reservation_id']], $reserve);
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }
}
