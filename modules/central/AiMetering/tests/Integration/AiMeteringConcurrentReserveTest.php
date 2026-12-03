<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Integration;

use Closure;
use ControLLM\Catalog\Ed25519SnapshotSigner;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Tariffler\AiCreditsMeterDefinition;
use DateTimeImmutable;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\AiMetering\Application\Actions\AuthorizeDispatchAction;
use FlexCrm\Modules\AiMetering\Application\Actions\RenewReservationAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReserveCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\SettleCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\SweepReservationsAction;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditSettlement;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringResult;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\TarifflerCreditsRepository;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;

#[Group('pg-integration')]
final class AiMeteringConcurrentReserveTest extends TestCase
{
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
            $reservations->update(['lease_until' => CommandJournal::now($db)->modify('-1 second')]);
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
            [$app, $db] = $fixture->boot();
            $funding = $this->seedFunding($app, $db);
            $key = $this->seedRateCard($app->make('db')->connection('control_plane'));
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
        self::assertSame(CommandResultCode::Succeeded, $assignment->resultCode);

        $funding = $app->make(ConfigureFunding::class);
        $definition = $app->make(AiCreditsMeterDefinition::class);
        $meter = $funding->registerMeter(
            $proof(ConfigureFunding::REGISTER_METER, 'ai.credits', 'p71-meter', ConfigureFunding::meterInput('1', $definition)),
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
        $app['db']->connection('control_plane')->transaction(function (PostgresConnection $owner) use ($account, $company, $pool): void {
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

    private function request(MeteringScope $scope, string $key, array $input): MeteringRequest
    {
        return new MeteringRequest($scope, hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
            WireDeadlineBudget::start(5_000), $input, 'p71-'.$key);
    }

    private function settlementRequest(MeteringScope $scope, MeteringResult $dispatch, bool $overdraft): MeteringRequest
    {
        $receipt = (object) [
            'physical_call_id' => 'p71-provider-call', 'dispatch_fence' => $dispatch->data['dispatch_fence'],
            'prompt_tokens' => 1, 'completion_tokens' => 1, 'reasoning_tokens' => 0, 'overdraft' => $overdraft,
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
            [$app, $db] = $fixture->boot();
            $funding = $this->seedFunding($app, $db);
            $key = $this->seedRateCard($app->make('db')->connection('control_plane'));
            $app['config']->set([
                'controllm.meter_id' => $funding['meter'],
                'controllm.rate_card_keys' => ['p71-key' => $key],
                'controllm.model_limits' => ['provider:model' => ['max_context_tokens' => 20, 'hard_max_output_tokens' => 10]],
                'controllm.credits_per_usd' => '100',
            ]);
            $scope = new MeteringScope($funding['account'], $funding['company'], 'p71');
            $attempt = strtoupper((string) Str::uuid7());
            $reserve = $app->make(ReserveCreditsAction::class)->execute($this->request($scope, 'reserve', [
                'provider' => 'provider', 'model' => 'model', 'prompt_tokens' => 1, 'max_output_tokens' => 1,
                'max_credits_per_run' => '10000', 'attempt_key' => $attempt,
            ]));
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
